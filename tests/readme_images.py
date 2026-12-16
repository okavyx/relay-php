"""Check the linked screenshots and banner without external dependencies."""
from pathlib import Path
import re
import struct
import sys
import zlib

root = Path(__file__).resolve().parents[1]
readme = (root / 'README.md').read_text(encoding='utf-8')
for name in ('banner', 'owner', 'guest'):
    path = f'docs/images/{name}.png'
    if name == 'banner':
        if not re.search(r'!\[[^\]]+\]\(' + re.escape(path) + r'\)', readme):
            sys.exit('Missing banner')
    elif f'src="{path}"' not in readme or f'href="{path}"' not in readme:
        sys.exit(f'Missing image or link for {name}')
    with (root / path).open('rb') as image:
        if image.read(8) != b'\x89PNG\r\n\x1a\n':
            sys.exit(f'Invalid PNG signature in {name}')
        while True:
            header = image.read(8)
            if len(header) != 8:
                sys.exit(f'Truncated PNG in {name}')
            length, kind = struct.unpack('>I4s', header)
            chunk = image.read(length)
            if len(chunk) != length or image.read(4) != struct.pack('>I', zlib.crc32(kind + chunk)):
                sys.exit(f'Damaged PNG in {name}')
            if kind == b'IEND':
                break
print('README banner and both screenshots passed')
