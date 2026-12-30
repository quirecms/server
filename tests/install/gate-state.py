"""Whether the Docker gate's state file holds what its scope files claim, and what it held before.

gate-state.py <state.json> <scopes folder> [<an earlier state.json>]: says what's wrong, and exits 1.
"""
import json
import pathlib
import sys

VERSION = 2


def read(path):
    return json.loads(pathlib.Path(path).read_text())


def plain(scopes):
    """The scopes with their lists sorted: each list is a set."""
    return {name: {key: sorted(value) if isinstance(value, list) else value for key, value in claims.items()}
            for name, claims in scopes.items()}


def problems(state, files, before):
    if state.get('version') != VERSION:
        yield f"its version is {state.get('version')}, not {VERSION}"
    if 'removing' in state:
        yield f"it has removals started: {state['removing']}"
    held = plain(state.get('scopes', {}))
    if not files:
        yield 'no scope file was found'
    if sorted(held) != sorted(files):
        yield f'it holds {sorted(held)}, and the scope files are {sorted(files)}'
    for name in held.keys() & files.keys():
        for key in ('owner', 'prefixes', 'images', 'builders'):
            wanted = plain({name: files[name]})[name].get(key)
            if held[name].get(key) != wanted:
                yield f'{name}: its {key} is {held[name].get(key)}, and its file says {wanted}'
    if before is not None and held != plain(before.get('scopes', {})):
        yield 'its scopes are not those it held before'


found = list(problems(
    read(sys.argv[1]),
    {path.stem: read(path) for path in pathlib.Path(sys.argv[2]).glob('*.json')},
    read(sys.argv[3]) if len(sys.argv) > 3 else None,
))
for problem in found:
    print(f'    {problem}')
sys.exit(1 if found else 0)
