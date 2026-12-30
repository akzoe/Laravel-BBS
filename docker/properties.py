"""Select offline regression properties by related commit or domain."""
import argparse
from pathlib import Path
import subprocess

here = Path(__file__).resolve().parent
cases = {
    'check-properties-boards.php': 'boards',
    'check-properties-account.php': '6895149 a6b9d91 e1164bd 894b990 account',
    'check-properties-api.py': '1ead3f1 legacy-api',
    'check-properties-catalog.php': '894b990 d88e68e 598d547 6c31310 052b6ae catalog',
    'check-properties-forum.php': '24737b1 8c39660 e876b61 894b990 moderation',
    'check-properties-import.php': '473ccd1 661628e e2073b6 894b990 import',
    'check-properties-knowledge.php': '6895149 8c39660 knowledge',
    'check-properties-money.php': '8fcfd24 007e849 894b990 249dd81 payment',
    'check-properties-recovery.php': '0943e5d 5978c95 aad8239 d216fcb 894b990 recovery',
    'check-properties-refunds.php': '249dd81 894b990 refunds',
    'check-properties-render.php': 'c4f3227 f7a41be 6895149 editor',
    'check-properties-reporting.php': '894b990 82400f2 metrics',
    'check-properties-startup.py': 'ba45f07 bbbdc43 341b168 8bb1147 startup',
    'check-properties-views.php': '196c874 6af6747 a6b9d91 2546573 views search',
    'check-architecture.php': '196c874 5ce669a a1e8a69 routes',
    'check-thread-links.php': '196c874 links',
    'check-design.php': 'ba45f07 c0ede89 e876b61 a606968 6af6747 forms',
    'check-deployment.php': '457d009 465184a 196c874 deployment',
    'lint.php': '5e31eee c0ede89 465184a 427fbd2 e876b61 startup',
}


def validate_cases():
    missing = {name for name in cases if not (here / name).is_file()}
    unmapped = {p.name for p in here.glob('check-properties-*') if p.suffix in {'.php', '.py'}} - cases.keys()
    if missing or unmapped or not cases or not all(keys.split() for keys in cases.values()):
        raise SystemExit(f'Invalid property registry: missing={sorted(missing)}, unmapped={sorted(unmapped)}')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('selector', nargs='?', choices=sorted({key for keys in cases.values() for key in keys.split()}))
    args = parser.parse_args()
    validate_cases()
    for path, keys in cases.items():
        if args.selector and args.selector not in keys.split():
            continue
        print(path, keys, flush=True)
        interpreter = ['php'] if path.endswith('.php') else ['python3', '-B']
        subprocess.run([*interpreter, str(here / path)], cwd=here.parent, check=True)
