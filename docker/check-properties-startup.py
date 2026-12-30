from pathlib import Path
import os
import shutil
import subprocess
import tempfile

root = Path(__file__).resolve().parents[1]
(root / 'tmp').mkdir(exist_ok=True)
with tempfile.TemporaryDirectory(dir=root / 'tmp') as scratch:
    site = Path(scratch)
    (site / 'includes').mkdir()
    shutil.copyfile(root / 'zhongkao/includes/env_loader.php', site / 'includes/env_loader.php')
    values = ['0', '42', 'x=y', '中文', 'two words', 'a#b', 'first\nsecond']
    lines = []
    for i, value in enumerate(values):
        for j, quote in enumerate(['"', "'"]):
            lines.append(f"TRIAL_{i}_{j}={quote}" + value.replace('\n', r'\n') + quote)
    (site / '.env').write_text('\n'.join(lines) + '\nTRIAL_COMMENT=42 # note\n')
    for disabled in ('', 'putenv'):
        subprocess.run(['php', '-d', f'disable_functions={disabled}', '-r', """
            const MVP_INIT = true;
            require 'includes/env_loader.php';
            foreach (array_slice($argv, 1) as $i => $value) {
                foreach ([0, 1] as $j) {
                    if (env("TRIAL_{$i}_$j") !== $value) throw new RuntimeException("value $i quote $j");
                }
            }
            if (env('TRIAL_COMMENT') !== '42') throw new RuntimeException('comment');
        """, '--', *values], cwd=site, env={'PATH': os.environ['PATH']}, check=True)

    pilots = ['zhongkao', 'coffee', 'sheying']
    for command, targets in [('seed-pilots', pilots), ('seed-posts', ['']), *[('seed-posts', [s]) for s in pilots]]:
        for failure in range(len(targets) + 1):
            args = [command] if command == 'seed-pilots' or not targets[0] else [command, *targets]
            probe = """
                PATH=/dev/null
                uname() { echo Linux; }
                dirname() { echo "${1%/*}"; }
                calls=0
                docker() {
                    calls=$((calls+1))
                    echo "$*"
                    if [ "$calls" = "$FAIL_AT" ]; then return 42; fi
                }
                . "$0"
            """
            run = subprocess.run(['sh', '-c', probe, str(root / 'docker/forum-local'), *args],
                                 env={'FAIL_AT': str(failure)}, capture_output=True, text=True)
            rows = run.stdout.splitlines()
            suffix = 'exec -T --user www-data platform php /opt/seed-launch-posts.php'
            expected = targets[:failure or len(targets)]
            if run.returncode != (42 if failure else 0) or len(rows) != len(expected) or any(
                    not row.rstrip().endswith((suffix + ' ' + target).rstrip()) for row, target in zip(rows, expected)):
                raise SystemExit(f'{args} {failure=} {rows=} {run.stderr}')
print('PASS startup with and without putenv, launch user, pilot order and stop on first error')
