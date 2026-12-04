"""Supply 44.1 kHz stereo PCM to the Apple TV sender in Symcon."""

from contextlib import closing
import json
from pathlib import Path
import ssl
import sys
import time

sys.path.insert(0, str(Path(sys.prefix) / 'site'))

import certifi
import miniaudio


def write_pcm(samples, destination):
    for index, block in enumerate(samples):
        # Limit buffered audio to two seconds, including when the receiver stalls.
        if index >= 8:
            previous = destination / f'{index - 8:08d}.pcm'
            while previous.exists():
                time.sleep(0.02)
        if sys.byteorder != 'little':
            block.byteswap()
        target = destination / f'{index:08d}.pcm'
        pending = target.with_suffix('.tmp')
        pending.write_bytes(block.tobytes())
        pending.replace(target)


def main():
    request = json.load(sys.stdin)
    destination = Path(request['output'])
    settings = dict(output_format=miniaudio.SampleFormat.SIGNED16, nchannels=2,
                    sample_rate=44100, frames_to_read=11025)
    if request['live']:
        context = ssl.create_default_context(cafile=certifi.where())
        with closing(miniaudio.IceCastClient(request['input'], ssl_context=context)) as station:
            with closing(miniaudio.stream_any(station, station.audio_format, **settings)) as samples:
                write_pcm(samples, destination)
    else:
        with closing(miniaudio.stream_file(request['input'], seek_frame=request['frames'], **settings)) as samples:
            write_pcm(samples, destination)


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, miniaudio.MiniaudioError, RuntimeError):
        sys.exit(1)
