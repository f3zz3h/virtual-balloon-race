#!/usr/bin/env python3
"""Build data/land-mask.dat, the land/sea grid the plugin reads offline.

Source: Natural Earth 1:10m "land" and "minor islands" (public domain),
https://www.naturalearthdata.com/ . Download the GeoJSON files, then run:

    python3 tools/build-land-mask.py ne_10m_land.geojson ne_10m_minor_islands.geojson

Needs Pillow. Lakes count as land.

File format (little-endian):
    8 bytes   magic "LVBRLND1"
    uint16    columns (longitude cells, from -180 eastwards)
    uint16    rows (latitude cells, from +90 southwards)
    uint32 x (rows + 1)  byte offset of each row's data, from the start of the file
    per row:  uint16 column numbers where the row switches between sea and land,
              starting as sea at column 0.
"""
import json
import struct
import sys

from PIL import Image, ImageDraw

STEP = 0.05  # degrees per cell (about 5.5 km north-south)
SUPER = 2    # draw at a finer scale, then call a cell land if any of it is land

OUT = 'data/land-mask.dat'


def rings(geometry):
    if geometry['type'] == 'Polygon':
        yield geometry['coordinates']
    elif geometry['type'] == 'MultiPolygon':
        for poly in geometry['coordinates']:
            yield poly


def main(paths):
    cols = round(360 / STEP)
    rows = round(180 / STEP)
    w, h = cols * SUPER, rows * SUPER
    img = Image.new('1', (w, h), 0)
    draw = ImageDraw.Draw(img)

    def px(pt):
        return ((pt[0] + 180) / 360 * w, (90 - pt[1]) / 180 * h)

    for path in paths:
        with open(path) as f:
            data = json.load(f)
        for feature in data['features']:
            for poly in rings(feature['geometry']):
                draw.polygon([px(p) for p in poly[0]], fill=1)
                for hole in poly[1:]:
                    draw.polygon([px(p) for p in hole], fill=0)

    if SUPER > 1:
        # A cell is land if any sub-pixel is land, so small islands survive.
        img = img.convert('L').reduce(SUPER).point(lambda v: 255 if v > 0 else 0).convert('1')

    pix = img.load()
    body = bytearray()
    offsets = []
    header = 8 + 4 + 4 * (rows + 1)
    for r in range(rows):
        offsets.append(header + len(body))
        state = 0
        for c in range(cols):
            v = 1 if pix[c, r] else 0
            if v != state:
                body += struct.pack('<H', c)
                state = v
    offsets.append(header + len(body))

    with open(OUT, 'wb') as f:
        f.write(b'LVBRLND1')
        f.write(struct.pack('<HH', cols, rows))
        f.write(struct.pack('<%dI' % (rows + 1), *offsets))
        f.write(body)

    print('%s: %d x %d cells, %d bytes' % (OUT, cols, rows, header + len(body)))


if __name__ == '__main__':
    main(sys.argv[1:])
