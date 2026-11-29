"""Local AirPlay sender managed by the Symcon Musikzentrale."""
import argparse
import asyncio
import hmac
from io import BytesIO
import ipaddress
import json
from pathlib import Path
import secrets
import tempfile
import time
from urllib.parse import urlsplit

from aiohttp import BasicAuth, ClientError, ClientSession, ClientTimeout, web
from PIL import Image
import pyatv
from pyatv.const import DeviceState, Protocol
from pyatv.interface import MediaMetadata
from yarl import URL


ARTWORK_LIMIT = 512 * 1024


class AirPlaySender:
    def __init__(self):
        self.receivers = {}
        self.recipient = ''
        self.tracks = []
        self.source = {}
        self.position = 0
        self.atv = None
        self.task = None
        self.failure = ''
        self.volume = None
        self.last_request = time.monotonic()
        self.lock = asyncio.Lock()

    async def discover(self, host):
        address = ipaddress.IPv4Address(host)
        if not address.is_private or address.is_loopback:
            raise ValueError('Die AirPlay-Adresse muss im lokalen Netz liegen.')
        devices = await pyatv.scan(asyncio.get_running_loop(), hosts=[str(address)],
                                  protocol={Protocol.RAOP}, timeout=2)
        self.receivers = {device.identifier:device for device in devices if device.identifier}
        return {'outputs':[{'id':key, 'name':device.name, 'address':str(device.address)}
                           for key, device in self.receivers.items()]}

    async def stop(self):
        task = self.task
        self.task = None
        if task is not None and not task.done():
            task.cancel()
            await asyncio.gather(task, return_exceptions=True)

    def launch(self):
        self.failure = ''
        self.task = asyncio.create_task(self.play())

    async def play(self):
        try:
            self.atv = await pyatv.connect(self.receivers[self.recipient], asyncio.get_running_loop(), protocol=Protocol.RAOP)
            if self.volume is not None:
                await self.atv.audio.set_volume(self.volume)
            while self.position < len(self.tracks):
                item = self.tracks[self.position]
                metadata = MediaMetadata(title=item.get('title'), artist=item.get('artist'), album=item.get('album'))
                if item.get('kind') == 'station':
                    await self.atv.stream.stream_file(item['url'], metadata=metadata)
                else:
                    await self.play_track(item, metadata)
                self.position += 1
        except asyncio.CancelledError:
            raise
        except Exception as error:
            self.failure = type(error).__name__
        finally:
            if self.atv is not None:
                close = self.atv.close()
                self.atv = None
                if close:
                    await asyncio.gather(*close, return_exceptions=True)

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
            await self.atv.stream.stream_file(str(path), metadata=metadata)

    async def dispatch(self, action, data):
        if action == 'ping':
            return {'ok':True}
        async with self.lock:
            if action == 'discover':
                return await self.discover(data['address'])
            if action == 'play':
                recipient, tracks = data['recipient'], data['tracks']
                if recipient not in self.receivers:
                    await self.discover(data['address'])
                if recipient not in self.receivers:
                    raise ValueError('AirPlay-Empfänger erneut suchen.')
                if not isinstance(tracks, list) or not 1 <= len(tracks) <= 50:
                    raise ValueError('Keine gültigen AirPlay-Titel.')
                for track in tracks:
                    url = urlsplit(track['url'])
                    if url.scheme not in ('http', 'https') or not url.hostname or url.username or url.password:
                        raise ValueError('AirPlay benötigt eine direkte HTTP- oder HTTPS-Audioquelle.')
                await self.stop()
                self.recipient, self.tracks, self.position = recipient, tracks, 0
                self.source = data.get('source', {})
                self.volume = data.get('initial_volume')
                self.launch()
                return {'ok':True}
            if action == 'status':
                if data['recipient'] not in self.receivers:
                    await self.discover(data['address'])
                return await self.status(data['recipient'])
            if data['recipient'] != self.recipient:
                raise ValueError('Auf diesem AirPlay-Empfänger läuft keine Wiedergabe der Musikzentrale.')
            if action == 'stop':
                await self.stop()
                self.failure = ''
            elif action in ('next', 'previous', 'start'):
                step = {'next':1, 'previous':-1, 'start':0}[action]
                position = self.position + step
                if not 0 <= position < len(self.tracks):
                    raise ValueError('Kein weiterer Titel der AirPlay-Wiedergabeliste.')
                await self.stop()
                self.position = position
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
        if recipient not in self.receivers:
            return {'state':'unavailable'}
        if recipient != self.recipient or self.task is None:
            return {'state':'stopped'}
        if self.task.done():
            return {'state':'error', 'playback_error':self.failure} if self.failure else {'state':'stopped'}
        item = self.tracks[self.position]
        state = 'buffering'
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
        if item.get('kind') == 'station':
            return {'state':state,'station':item['title'],'volume':volume}
        return {key:item[key] for key in ('title','artist','album','cover_url') if key in item} | {
            'state':state, 'volume':volume}


async def main(folder):
    sender = AirPlaySender()
    token = secrets.token_hex(32)
    ready = folder / 'sender.json'
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)

    async def request(req):
        if not hmac.compare_digest(req.headers.get('X-AirPlay-Key', ''), token):
            raise web.HTTPForbidden()
        sender.last_request = time.monotonic()
        try:
            result = await sender.dispatch(req.match_info['action'], await req.json())
        except (KeyError, ValueError, TypeError) as error:
            return web.json_response({'error':str(error)})
        except Exception as error:
            return web.json_response({'error':'AirPlay-Sender: ' + type(error).__name__})
        return web.json_response(result)

    async def idle_timeout():
        while sender.atv is not None or time.monotonic() - sender.last_request < 90:
            await asyncio.sleep(5)

    app = web.Application(client_max_size=262144)
    app.router.add_post('/{action}', request)
    runner = web.AppRunner(app, access_log=None)
    await runner.setup()
    site = web.TCPSite(runner, '127.0.0.1', 0)
    await site.start()
    port = runner.addresses[0][1]
    pending = folder / (token + '.tmp')
    pending.write_text(json.dumps({'port':port,'token':token}), encoding='utf-8')
    pending.replace(ready)
    try:
        await idle_timeout()
    finally:
        await sender.stop()
        await runner.cleanup()
        if ready.exists() and json.loads(ready.read_text(encoding='utf-8')).get('token') == token:
            ready.unlink()


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('state_dir', type=Path)
    args = parser.parse_args()
    asyncio.run(main(args.state_dir))
