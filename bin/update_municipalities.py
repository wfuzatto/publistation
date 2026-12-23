#!/usr/bin/env python3
"""Refresh the bundled municipality reference from a pinned, MIT-licensed source."""
import csv
import io
import json
from pathlib import Path
from urllib.request import Request, urlopen

ROOT = Path(__file__).resolve().parents[1]
SOURCE_COMMIT = "503e2f70bbf1b4b7ec0b1f68b09086ccc38fe861"
SOURCE = "https://raw.githubusercontent.com/kelvins/Municipios-Brasileiros/" + SOURCE_COMMIT
IBGE = "https://servicodados.ibge.gov.br/api/v1/localidades/municipios"
POPULATION = "https://servicodados.ibge.gov.br/api/v3/agregados/4709/periodos/2022/variaveis/93?localidades=N6[all]"


def download(url: str) -> bytes:
    with urlopen(Request(url, headers={"User-Agent": "PubliStation-reference-updater/1.0"}), timeout=45) as response:
        return response.read()


def main() -> None:
    source = csv.DictReader(io.StringIO(download(SOURCE + "/csv/municipios.csv").decode("utf-8-sig")))
    coordinates = {row["codigo_ibge"]: (row["latitude"], row["longitude"]) for row in source}
    official = json.loads(download(IBGE))
    population_data = json.loads(download(POPULATION))
    populations = {item['localidade']['id']: item['serie']['2022'] for item in population_data[0]['resultados'][0]['series']}
    rows = []
    for municipality in official:
        code = str(municipality["id"])
        state = (municipality.get("microrregiao") or {}).get("mesorregiao", {}).get("UF", {}).get("sigla")
        state = state or ((municipality.get("regiao-imediata") or {}).get("regiao-intermediaria") or {}).get("UF", {}).get("sigla")
        if code not in coordinates or not state:
            raise RuntimeError("Reference is missing coordinates or state for IBGE code " + code)
        lat, lon = map(float, coordinates[code])
        if not (-34 <= lat <= 6 and -74 <= lon <= -32):
            raise RuntimeError("Invalid coordinates for IBGE code " + code)
        population = populations.get(code, '')
        rows.append((code, municipality["nome"], state, lat, lon, int(population) if population.isdigit() else ''))
    if len(rows) < 5500:
        raise RuntimeError("Unexpectedly small IBGE municipality response")
    directory = ROOT / "data"
    directory.mkdir(exist_ok=True)
    with (directory / "municipalities.csv").open("w", encoding="utf-8", newline="") as output:
        writer = csv.writer(output, lineterminator="\n")
        writer.writerow(("ibge_code", "name", "state", "latitude", "longitude", "population_2022"))
        writer.writerows(sorted(rows))
    (directory / "LICENSE-municipalities.txt").write_bytes(download(SOURCE + "/LICENSE"))
    print("Municipalities written:", len(rows))


if __name__ == "__main__":
    main()
