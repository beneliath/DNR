#!/usr/bin/env python3
"""Build the offline Analytics AI US city and ZIP index from GeoNames (CC BY 4.0).

Pass paths to downloaded US.zip and cities500.zip, or omit both to refresh.
Sources, license and changes are documented in src/data/analytics-us-locations.txt.
"""
from collections import defaultdict
from gzip import GzipFile
from io import BytesIO
from pathlib import Path
import sys
from urllib.request import urlopen
from zipfile import ZipFile

OUTPUT = Path(__file__).resolve().parents[1] / "src/data/analytics-us-locations.tsv.gz"


def rows(path, name, source):
    if not path:
        with urlopen("https://download.geonames.org/export/" + source, timeout=90) as response:
            path = BytesIO(response.read())
    with ZipFile(path) as archive, archive.open(name) as stream:
        for line in stream:
            yield line.decode("utf-8").rstrip("\r\n").split("\t")


def build(postal=None, cities=None):
    codes = {}
    localities = defaultdict(list)
    for row in rows(postal, "US.txt", "zip/US.zip"):
        code, city, state = row[1], row[2], row[4]
        if not state or state == "MH" or not city or not row[9] or not row[10]:
            continue
        point = float(row[9]), float(row[10])
        codes[code] = (city, state, *point)
        localities[city, state].append(point)

    # Prefer populated places over administrative areas or a ZIP average.
    centers = {}
    for row in rows(cities, "cities500.txt", "dump/cities500.zip"):
        if row[8] != "US" or row[6] != "P" or row[7] in ("PPLX", "PPLH", "PPLQ"):
            continue
        key = row[2], row[10]
        candidate = int(row[14] or 0), float(row[4]), float(row[5])
        if key not in centers or candidate[0] > centers[key][0]:
            centers[key] = candidate
    if len(codes) < 40000 or len(centers) < 15000:
        raise ValueError("Incomplete GeoNames data")

    with GzipFile(filename=OUTPUT, mode="wb", mtime=0) as file:
        def write(code, city, state, lat, lon):
            file.write(f"{code}\t{city}\t{state}\t{lat:.5f}\t{lon:.5f}\n".encode())
        for code, record in sorted(codes.items()):
            write(code, *record)
        for key in sorted(set(localities) | set(centers)):
            if key in centers:
                point = centers[key][1:]
            else:
                point = [sum(axis) / len(axis) for axis in zip(*localities[key])]
            write("", *key, *point)
    print(f"Wrote {len(codes)} ZIPs and {len(set(localities) | set(centers))} cities to {OUTPUT}")


if __name__ == "__main__":
    build(*sys.argv[1:])
