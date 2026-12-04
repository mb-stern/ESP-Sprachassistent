"""Local AirPlay sender managed by the Symcon Musikzentrale."""
import argparse
import asyncio
from contextvars import ContextVar
from dataclasses import dataclass
import hmac
from io import BytesIO
import ipaddress
import json
from pathlib import Path
import secrets
import struct
import sys
import tempfile
import time
from urllib.parse import urlsplit
from xml.etree import ElementTree

sys.path.insert(0, str(Path(sys.prefix) / 'site'))

from aiohttp import BasicAuth, ClientError, ClientSession, ClientTimeout, web
from PIL import Image
import pyatv
from pyatv import exceptions
from pyatv.const import DeviceState, Protocol
from pyatv.interface import MediaMetadata
from pyatv.protocols import raop
from pyatv.protocols.raop import audio_source, stream_client, timing
from pyatv.protocols.raop.protocols import TimingServer
from pyatv.protocols.raop.protocols import airplayv2
from pyatv.storage.file_storage import FileStorage
from pyatv.support.http import decode_bplist_from_body
from pyatv.support.rtsp import RtspSession
from yarl import URL


ARTWORK_LIMIT = 512 * 1024
SENDER_PROTOCOL = 7
SONOS_TIMING = ContextVar('sonos_timing', default=None)
TRACK_OFFSET = ContextVar('track_offset', default=0)
TRACK_PROGRESS = ContextVar('track_progress', default=None)


@dataclass
class TrackProgress:
    seconds: float = 0.0


class AirPlaySetupTimeout(TimeoutError):
    pass


class AirPlayStorage(FileStorage):
    def _save_file(self, dumped):
        target = Path(self._filename)
        handle = tempfile.NamedTemporaryFile(mode='w', encoding='utf-8', dir=target.parent, delete=False)
        temporary = Path(handle.name)
        try:
            with handle:
                json.dump(dumped, handle)
            temporary.replace(target)
        finally:
            temporary.unlink(missing_ok=True)


def airplay_error(error):
    if isinstance(error, exceptions.HttpError):
        status = error.status_code
        if status in (401, 403, 470):
            return f'AirPlay-Zugriff abgewiesen (HTTP {status}). Beim Apple TV die Kopplung prüfen.'
        return f'AirPlay-Empfänger meldet HTTP {status}.'
    if isinstance(error, (exceptions.AuthenticationError, exceptions.NoCredentialsError)):
        return 'AirPlay-Authentifizierung fehlgeschlagen. Beim Apple TV die Kopplung prüfen.'
    if isinstance(error, TimeoutError):
        return 'Apple TV hat nicht rechtzeitig geantwortet.'
    return type(error).__name__


class SonosTimingServer(TimingServer):
    def connection_made(self, transport):
        super().connection_made(transport)
        sockets = SONOS_TIMING.get()
        self.probe_active = sockets is not None
        if self.probe_active:
            sockets[self.port] = transport

    def datagram_received(self, data, addr):
        if self.probe_active and len(data) > 1 and data[1] == 0xd3:
            return  # The reply to the sender's timing request needs no response.
        super().datagram_received(data, addr)


class SonosRtspSession(RtspSession):
    audio_drained = False

    async def setup(self, headers=None, body=None):
        sockets = SONOS_TIMING.get()
        if sockets is not None and isinstance(body, dict) and body.get('streams'):
            # Sonos can acknowledge raw PCM but render silence. Negotiate ALAC stereo instead.
            body = {**body, 'streams': [{**stream, 'audioFormat': 0x40000, 'ct': 2} for stream in body['streams']]}
        try:
            response = await super().setup(headers=headers, body=body)
        except TimeoutError as error:
            if isinstance(body, dict) and 'streams' in body:
                stage = 'AirPlay 2 · Audiokanal ohne Antwort. Das Sitzungs-SETUP wurde bestätigt.'
            elif isinstance(body, dict) and 'timingPort' in body:
                stage = 'AirPlay 2 · Sitzungs-SETUP ohne Antwort nach der Authentifizierung.'
            elif headers and 'Transport' in headers:
                stage = 'AirPlay 1 · Audio-SETUP ohne Antwort nach ANNOUNCE.'
            else:
                stage = 'AirPlay · SETUP ohne Antwort.'
            raise AirPlaySetupTimeout(stage) from error
        if sockets is not None and isinstance(body, dict) and 'timingPort' in body:
            transport = sockets.get(body['timingPort'])
            peer_port = decode_bplist_from_body(response).get('timingPort')
            if transport is not None and isinstance(peer_port, int) and 0 < peer_port <= 65535:
                # Sonos can leave the second SETUP unanswered until the UDP timing path is active.
                request = struct.pack('!BBHIQQQ', 0x80, 0xd2, 7, 0, 0, 0, timing.ntp_now())
                transport.sendto(request, (self.connection.remote_ip, peer_port))
                await asyncio.sleep(0.4)
        return response

    async def teardown(self, rtsp_session):
        if not self.audio_drained:
            return await super().teardown(rtsp_session)
        if self.connection.transport is None:
            return None
        try:
            return await asyncio.wait_for(super().teardown(rtsp_session), timeout=1.5)
        except (TimeoutError, ConnectionError, exceptions.ConnectionLostError):
            # Sonos may close the control connection once the final audio is delivered.
            # Allow pyatv to clean up the audio sockets before the next track starts.
            return None


class PlaybackStreamClient(stream_client.StreamClient):
    async def _stream_data(self, source, transport):
        await super()._stream_data(source, transport)
        if SONOS_TIMING.get() is not None and not transport.is_closing():
            self.rtsp.audio_drained = self.context.padding_sent >= self.context.latency

    async def _send_packet(self, source, first_packet, transport):
        sent = await super()._send_packet(source, first_packet, transport)
        progress = TRACK_PROGRESS.get()
        if sent and progress is not None:
            # RAOP timestamps run ahead of the audio heard at the receiver.
            progress.seconds = max(0.0, self.context.position - self.context.latency / self.context.sample_rate)
        return sent


class SonosAirPlayV2(airplayv2.AirPlayV2):
    async def send_audio_packet(self, transport, rtp_header, audio):
        if SONOS_TIMING.get() is not None:
            audio = alac_stereo_frame(audio)
        return await super().send_audio_packet(transport, rtp_header, audio)


class ResumableFileSource(audio_source.FileSource):
    @classmethod
    async def open(cls, filename, sample_rate, channels, sample_size):
        source = await super().open(filename, sample_rate, channels, sample_size)
        frame_size = channels * sample_size
        source.pos = min(len(source.samples), int(TRACK_OFFSET.get() * sample_rate) * frame_size)
        source.start_position = source.pos
        return source

    @property
    def duration(self):
        return round((len(self.samples) - self.start_position) / (self.sample_size * self.channels * self.sample_rate))


def alac_stereo_frame(audio):
    # pyatv supplies big-endian 16-bit interleaved stereo. Write an ALAC channel
    # pair with an explicit frame count and the uncompressed samples.
    channel_pair = (1 << 20) | (1 << 3) | 1  # CPE, frame count present, uncompressed
    prefix = (channel_pair << 32) | (len(audio) // 4)
    samples = (prefix << (len(audio) * 8)) | int.from_bytes(audio, 'big')
    end_tag = 7
    frame = ((samples << 3) | end_tag) << 6  # END and byte alignment
    return frame.to_bytes(len(audio) + 8, 'big')


def install_sonos_timing():
    # pyatv 0.18 creates these objects internally; this process has one active playback task.
    raop.RtspSession = SonosRtspSession
    raop.StreamClient = PlaybackStreamClient
    stream_client.TimingServer = SonosTimingServer
    airplayv2.AirPlayV2 = SonosAirPlayV2
    audio_source.FileSource = ResumableFileSource


class AirPlaySender:
    def __init__(self, storage=None, storage_error=False):
        self.receivers = {}
        self.recipient = ''
        self.tracks = []
        self.source = {}
        self.position = 0
        self.offset = 0
        self.track_progress = TrackProgress()
        self.paused = False
        self.atv = None
        self.task = None
        self.failure = ''
        self.volume = None
        self.sonos = False
        self.last_request = time.monotonic()
        self.lock = asyncio.Lock()
        self.storage = storage
        self.storage_error = storage_error
        self.pairing = None

    async def resolve(self, recipient, host):
        address = ipaddress.IPv4Address(host)
        if not address.is_private or address.is_loopback:
            raise ValueError('Die AirPlay-Adresse muss im lokalen Netz liegen.')
        known = self.receivers.get(recipient)
        if known is not None and known.address == address:
            return
        devices = await pyatv.scan(asyncio.get_running_loop(), hosts=[str(address)],
                                  protocol={Protocol.RAOP}, timeout=2)
        for device in devices:
            if device.address == address and device.identifier and device.identifier.lower() == recipient.lower():
                self.receivers[recipient] = device
                return
        raise ValueError('AirPlay-Empfänger ist gerade nicht erreichbar. Bei einer neuen Adresse erneut im lokalen Netz suchen.')

    async def stop(self):
        task = self.task
        self.task = None
        if task is not None and not task.done():
            task.cancel()
            await asyncio.gather(task, return_exceptions=True)

    async def close_pairing(self):
        pending, self.pairing = self.pairing, None
        if pending is not None:
            await pending[1].close()

    async def begin_pairing(self, recipient, address):
        if self.storage_error:
            raise ValueError('Die Kopplungsdatei auf dem Symcon-Server ist nicht lesbar.')
        await self.close_pairing()
        await self.resolve(recipient, address)
        handler = await pyatv.pair(self.receivers[recipient], Protocol.RAOP, asyncio.get_running_loop(),
                                   storage=self.storage, name='Symcon Musikzentrale')
        try:
            await asyncio.wait_for(handler.begin(), timeout=7)
        except BaseException:
            await handler.close()
            raise
        self.pairing = (recipient, handler, time.monotonic() + 120)

    async def finish_pairing(self, recipient, pin):
        if not isinstance(pin, str) or len(pin) != 4 or not pin.isascii() or not pin.isdigit():
            raise ValueError('Bitte den vierstelligen Code vom Apple TV eingeben.')
        if self.pairing is None or self.pairing[0] != recipient:
            raise ValueError('Zuerst für dieses Apple TV «PIN anzeigen» wählen.')
        if time.monotonic() >= self.pairing[2]:
            await self.close_pairing()
            raise ValueError('Der Code ist abgelaufen. Bitte einen neuen PIN anzeigen.')
        handler = self.pairing[1]
        try:
            handler.pin(int(pin))
            await asyncio.wait_for(handler.finish(), timeout=9)
            if not handler.has_paired:
                raise ValueError('Apple TV hat die Kopplung nicht bestätigt.')
            if self.storage is not None:
                await self.storage.save()
        finally:
            await self.close_pairing()

    def launch(self):
        self.failure = ''
        self.paused = False
        self.task = asyncio.create_task(self.play())

    async def close_receiver(self):
        atv, self.atv = self.atv, None
        if atv is not None:
            close = atv.close()
            if close:
                await asyncio.gather(*close, return_exceptions=True)

    async def current_sonos_volume(self):
        address = self.receivers[self.recipient].address
        service = 'urn:schemas-upnp-org:service:RenderingControl:1'
        body = ('<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
                f'<u:GetVolume xmlns:u="{service}"><InstanceID>0</InstanceID><Channel>Master</Channel>'
                '</u:GetVolume></s:Body></s:Envelope>')
        headers = {'SOAPACTION': f'"{service}#GetVolume"', 'Content-Type': 'text/xml; charset=utf-8'}
        try:
            async with ClientSession(timeout=ClientTimeout(total=0.7)) as session:
                async with session.post(f'http://{address}:1400/MediaRenderer/RenderingControl/Control',
                                        data=body, headers=headers, allow_redirects=False) as reply:
                    if reply.status != 200:
                        return self.volume
                    document = ElementTree.fromstring(await reply.content.read(4096))
            volume = int(document.findtext('.//{*}CurrentVolume', ''))
            if 0 <= volume <= 100:
                return volume
        except (ClientError, TimeoutError, ElementTree.ParseError, ValueError):
            pass
        return self.volume

    async def play(self):
        scope = SONOS_TIMING.set({} if self.sonos else None)
        self.track_progress = TrackProgress()
        progress = TRACK_PROGRESS.set(self.track_progress)
        try:
            while self.position < len(self.tracks):
                item = self.tracks[self.position]
                metadata = MediaMetadata(title=item.get('title'), artist=item.get('artist'), album=item.get('album'))
                if self.atv is None:
                    if self.sonos:
                        SONOS_TIMING.get().clear()
                    self.atv = await pyatv.connect(self.receivers[self.recipient], asyncio.get_running_loop(),
                                                   protocol=Protocol.RAOP, storage=self.storage)
                    if self.volume is not None:
                        await self.atv.audio.set_volume(self.volume)
                if item.get('kind') == 'station':
                    await self.atv.stream.stream_file(item['url'], metadata=metadata)
                else:
                    await self.play_track(item, metadata)
                if self.sonos:
                    await self.close_receiver()
                self.offset = 0
                self.track_progress.seconds = 0.0
                self.position += 1
                if self.sonos and self.position < len(self.tracks):
                    self.volume = await self.current_sonos_volume()
        except asyncio.CancelledError:
            raise
        except AirPlaySetupTimeout as error:
            self.failure = str(error)
        except TimeoutError as error:
            self.failure = ('Der AirPlay-Empfänger antwortet nicht beim Einrichten des Audiostreams.'
                            if str(error).startswith('no response to SETUP ')
                            else 'Zeitüberschreitung beim Start der AirPlay-Wiedergabe.')
        except Exception as error:
            self.failure = airplay_error(error)
        finally:
            if self.failure and len(self.tracks) > 1:
                self.failure = f'Titel {self.position + 1} von {len(self.tracks)} · {self.failure}'
            try:
                await self.close_receiver()
            finally:
                TRACK_PROGRESS.reset(progress)
                SONOS_TIMING.reset(scope)

    def is_source_url(self, url):
        return URL(url).origin() == URL(self.source.get('url', '')).origin()

    def lms_auth(self, url):
        if self.source.get('provider') == 'lms' and self.source.get('user') and self.is_source_url(url):
            return BasicAuth(self.source['user'], self.source.get('password', ''), encoding='utf-8')
        return None

    async def album_artwork(self, session, url):
        if not url or self.source.get('provider') not in ('lms', 'plex'):
            return None
        try:
            address = URL(url)
            if address.user is not None or address.fragment or not self.is_source_url(address):
                return None
            headers = {}
            if self.source['provider'] == 'plex' and self.source.get('token'):
                headers['X-Plex-Token'] = self.source['token']
            async with session.get(address, headers=headers, auth=self.lms_auth(address), allow_redirects=False,
                                   timeout=ClientTimeout(total=1.9)) as reply:
                if reply.status != 200 or (reply.content_length or 0) > ARTWORK_LIMIT:
                    return None
                data = bytearray()
                async for chunk in reply.content.iter_chunked(65536):
                    if len(data) + len(chunk) > ARTWORK_LIMIT:
                        return None
                    data.extend(chunk)
        except (ClientError, TimeoutError, ValueError):
            return None
        try:
            with Image.open(BytesIO(data), formats=('JPEG', 'PNG', 'GIF', 'WEBP')) as image:
                if image.width * image.height > 12_000_000:
                    return None
                image.thumbnail((600, 600))
                output = BytesIO()
                image.convert('RGB').save(output, format='JPEG', quality=88)
                return output.getvalue()
        except (OSError, ValueError, Image.DecompressionBombError):
            return None

    async def play_track(self, item, metadata):
        # Read a seekable file for codec detection. This also works for server
        # downloads that have no filename extension in their URL.
        with tempfile.TemporaryDirectory(prefix='symcon-airplay-') as directory:
            path = Path(directory) / 'track'
            async with ClientSession(timeout=ClientTimeout(total=30)) as session:
                artwork = asyncio.create_task(self.album_artwork(session, item.get('cover_url')))
                try:
                    auth = self.lms_auth(item['url'])
                    async with session.get(item['url'], auth=auth, allow_redirects=auth is None) as reply:
                        if not 200 <= reply.status < 300:
                            raise ValueError(f'AirPlay-Audioquelle meldet HTTP {reply.status}.')
                        size = 0
                        with path.open('wb') as handle:
                            async for chunk in reply.content.iter_chunked(65536):
                                size += len(chunk)
                                if size > 96 * 1024 * 1024:
                                    raise ValueError('AirPlay-Titel ist grösser als 96 MB.')
                                handle.write(chunk)
                    metadata.artwork = await artwork
                finally:
                    if not artwork.done():
                        artwork.cancel()
                        await asyncio.gather(artwork, return_exceptions=True)
            offset = TRACK_OFFSET.set(self.offset)
            try:
                await self.atv.stream.stream_file(str(path), metadata=metadata)
            finally:
                TRACK_OFFSET.reset(offset)

    async def pause(self):
        if self.paused:
            return
        task = self.task
        if task is None or task.done() or self.position >= len(self.tracks):
            raise ValueError('Auf diesem AirPlay-Empfänger läuft keine Wiedergabe der Musikzentrale.')
        index = self.position
        item = self.tracks[index]
        position = 0 if item.get('kind') == 'station' else self.offset + self.track_progress.seconds
        await self.stop()
        self.position = index
        self.offset = position
        self.paused = True

    async def dispatch(self, action, data):
        if action == 'ping':
            return {'ok':True}
        if action == 'status':
            return await self.status(data['recipient'])
        async with self.lock:
            if action == 'pair_begin':
                await self.begin_pairing(data['recipient'], data['address'])
                return {'ok':True}
            if action == 'pair_finish':
                await self.finish_pairing(data['recipient'], data['pin'])
                return {'ok':True}
            if action == 'play':
                recipient, tracks = data['recipient'], data['tracks']
                if not isinstance(tracks, list) or not 1 <= len(tracks) <= 50:
                    raise ValueError('Keine gültigen AirPlay-Titel.')
                for track in tracks:
                    url = urlsplit(track['url'])
                    if url.scheme not in ('http', 'https') or not url.hostname or url.username or url.password:
                        raise ValueError('AirPlay benötigt eine direkte HTTP- oder HTTPS-Audioquelle.')
                await self.resolve(recipient, data['address'])
                await self.stop()
                self.recipient, self.tracks, self.position = recipient, tracks, 0
                self.offset = 0
                self.source = data.get('source', {})
                self.volume = data.get('initial_volume')
                self.sonos = data.get('sonos') is True
                self.launch()
                return {'ok':True}
            if data['recipient'] != self.recipient:
                raise ValueError('Auf diesem AirPlay-Empfänger läuft keine Wiedergabe der Musikzentrale.')
            if action == 'stop':
                await self.stop()
                self.failure = ''
                self.paused = False
                self.offset = 0
            elif action == 'pause':
                await self.pause()
            elif action in ('next', 'previous', 'start'):
                step = {'next':1, 'previous':-1, 'start':0}[action]
                position = self.position + step
                if not 0 <= position < len(self.tracks):
                    raise ValueError('Kein weiterer Titel der AirPlay-Wiedergabeliste.')
                await self.stop()
                self.position = position
                if action != 'start' or not self.paused:
                    self.offset = 0
                self.volume = data.get('initial_volume', self.volume)
                self.launch()
            elif action == 'volume':
                if self.atv is None:
                    raise ValueError('AirPlay verbindet sich noch.')
                await self.atv.audio.set_volume(data['volume'])
                self.volume = data['volume']
            else:
                raise ValueError('Unbekannter AirPlay-Befehl.')
            return {'ok':True}

    async def status(self, recipient):
        if recipient != self.recipient or (self.task is None and not self.paused):
            return {'state':'stopped'}
        if self.task is not None and self.task.done():
            return {'state':'error', 'playback_error':self.failure} if self.failure else {'state':'stopped'}
        if self.position >= len(self.tracks):
            return {'state':'stopped'}
        index = self.position
        item = self.tracks[index]
        state = 'paused' if self.paused else 'buffering'
        volume = None
        atv = self.atv
        if atv is not None:
            try:
                playback = await atv.metadata.playing()
                if playback.device_state == DeviceState.Playing:
                    state = 'playing'
                volume = round(atv.audio.volume)
            except Exception:
                pass
        commands = ['start', 'pause', 'stop']
        if index > 0:
            commands.append('previous')
        if index + 1 < len(self.tracks):
            commands.append('next')
        status = {'state':state, 'volume':volume, 'transport_commands':commands}
        if item.get('kind') == 'station':
            return status | {'station':item['title']}
        return status | {key:item[key] for key in ('title','artist','album','cover_url') if key in item}


async def main(folder):
    install_sonos_timing()
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)
    storage = AirPlayStorage(str(folder / 'pairings.json'), asyncio.get_running_loop())
    storage_error = False
    try:
        await storage.load()
    except (OSError, ValueError, exceptions.SettingsError):
        storage, storage_error = None, True
    sender = AirPlaySender(storage, storage_error)
    token = secrets.token_hex(32)
    ready = folder / 'sender.json'

    async def request(req):
        if not hmac.compare_digest(req.headers.get('X-AirPlay-Key', ''), token):
            raise web.HTTPForbidden()
        sender.last_request = time.monotonic()
        try:
            result = await sender.dispatch(req.match_info['action'], await req.json())
        except (KeyError, ValueError, TypeError) as error:
            return web.json_response({'error':str(error)})
        except exceptions.PairingError:
            return web.json_response({'error':'Apple TV hat die Kopplung abgewiesen. Bitte den Code erneut anzeigen und prüfen.'})
        except Exception as error:
            return web.json_response({'error':'AirPlay-Sender: ' + airplay_error(error)})
        return web.json_response(result)

    async def idle_timeout():
        while ((sender.task is not None and not sender.task.done()) or sender.paused
               or sender.pairing is not None or time.monotonic() - sender.last_request < 90):
            await asyncio.sleep(5)
            if sender.pairing and time.monotonic() >= sender.pairing[2]:
                async with sender.lock:
                    if sender.pairing and time.monotonic() >= sender.pairing[2]:
                        await sender.close_pairing()

    app = web.Application(client_max_size=262144)
    app.router.add_post('/{action}', request)
    runner = web.AppRunner(app, access_log=None)
    await runner.setup()
    site = web.TCPSite(runner, '127.0.0.1', 0)
    await site.start()
    port = runner.addresses[0][1]
    pending = folder / (token + '.tmp')
    pending.write_text(json.dumps({'protocol':SENDER_PROTOCOL,'port':port,'token':token}), encoding='utf-8')
    pending.replace(ready)
    try:
        await idle_timeout()
    finally:
        await sender.stop()
        await sender.close_pairing()
        await runner.cleanup()
        if ready.exists() and json.loads(ready.read_text(encoding='utf-8')).get('token') == token:
            ready.unlink()


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('state_dir', type=Path)
    args = parser.parse_args()
    asyncio.run(main(args.state_dir))
