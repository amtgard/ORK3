#!/usr/bin/env python3
"""Pack timezone-boundary-builder polygons into the file TimezoneLookup reads.

    python3 -m venv /tmp/tzb && /tmp/tzb/bin/pip install 'shapely>=2.1'
    curl -LO https://github.com/evansiroky/timezone-boundary-builder/releases/download/2026f/timezones.geojson.zip
    /tmp/tzb/bin/python tools/timezone-boundaries/build.py timezones.geojson.zip 2026f

Writes system/lib/ork3/data/timezone-boundaries.bin:

    line 1   JSON: {"release", "scale", "zones": [name, ...],
                    "polygons": [[zone, minLng, minLat, maxLng, maxLat, offset, length], ...]}
    after it each polygon's rings as varints: ring count, then for each ring its
             point count and its points as zigzag deltas (lng, lat), in units of
             1/scale degree. Offsets count from the byte after line 1.

Neighbours are simplified together (coverage_simplify), so a shared border stays
shared: no gaps and no overlaps appear between zones.
"""
import json
import pathlib
import sys
import zipfile

import shapely

SCALE = 10000        # 0.0001 degree, about 11 m
TOLERANCE = 0.002    # degrees; only points within a few hundred metres of a border can change zone

OUT = pathlib.Path(__file__).resolve().parents[2] / 'system/lib/ork3/data/timezone-boundaries.bin'


def varint(n):
    out = bytearray()
    while n > 127:
        out.append(n & 127 | 128)
        n >>= 7
    out.append(n)
    return out


def zigzag(n):
    return varint(n << 1 if n >= 0 else (-n << 1) - 1)


def pack_ring(ring):
    points = []
    for x, y in ring.coords[:-1]:
        p = (round(x * SCALE), round(y * SCALE))
        if not points or p != points[-1]:
            points.append(p)
    out = varint(len(points))
    px = py = 0
    for x, y in points:
        out += zigzag(x - px) + zigzag(y - py)
        px, py = x, y
    return out


def main(source, release):
    with zipfile.ZipFile(source) as z:
        features = json.load(z.open(z.namelist()[0]))['features']
    features.sort(key=lambda f: f['properties']['tzid'])
    zones = [f['properties']['tzid'] for f in features]
    shapes = shapely.coverage_simplify([shapely.geometry.shape(f['geometry']) for f in features], TOLERANCE)

    polygons, body = [], bytearray()
    for zone, shape in enumerate(shapes):
        for poly in shapely.get_parts(shape):
            if poly.is_empty:
                continue
            data = varint(1 + len(poly.interiors)) + pack_ring(poly.exterior)
            for hole in poly.interiors:
                data += pack_ring(hole)
            a, b, c, d = (round(v * SCALE) for v in poly.bounds)
            polygons.append([zone, a, b, c, d, len(body), len(data)])
            body += data
    head = json.dumps({'release': release, 'scale': SCALE, 'zones': zones, 'polygons': polygons}, separators=(',', ':'))
    OUT.write_bytes(head.encode() + b'\n' + body)
    print(f'{OUT.name}: {len(zones)} zones, {len(polygons)} polygons, {OUT.stat().st_size:,} bytes')


if __name__ == '__main__':
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    main(sys.argv[1], sys.argv[2])
