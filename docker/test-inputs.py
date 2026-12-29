import json
from pathlib import Path
import re
import sys
import tarfile


project, work = sys.argv[1], Path(sys.argv[2])
config = json.load(sys.stdin)
if not re.fullmatch(r'forum-(api|fleet|candidate)-[a-f0-9]{16}', project) or config['name'] != project:
    raise SystemExit('Expected an isolated test project')
root = Path.cwd()
paths = set()
yaml = ['''volumes:
  test-input: {}
services:
  inputs:
    profiles: [inputs]
    image: php:8.4-apache
    network_mode: none
    entrypoint: [tar, xf, '-', -C, /stage]
    volumes: ['test-input:/stage']''']
for name, service in config['services'].items():
    if name == 'fleet' and not project.startswith('forum-fleet-'):
        continue
    mounts = service.get('volumes', [])
    if not any(v['type'] == 'bind' for v in mounts):
        continue
    for mount in mounts.copy():
        if mount['type'] != 'bind':
            continue
        source = Path(mount['source']).relative_to(root)
        if not mount.get('read_only') or (root / source).resolve(strict=True) != root / source:
            raise SystemExit(f'Expected read-only input {source}')
        # Only the fleet worker seeds posts. The API suite starts with unseeded sites.
        if (project.startswith('forum-api-') and name == 'platform'
                and source == Path('Docs/100-site-posts.jsonl') and mount['target'] == '/opt/100-site-posts.jsonl'):
            mounts.remove(mount)
            continue
        paths.add(source)
        mount.pop('bind', None)
        mount.update(type='volume', source='test-input', volume={'subpath': str(source), 'nocopy': True})
    yaml.extend(['  ' + name + ':', '    volumes: !override ' + json.dumps(mounts)])

files = set()
for path in paths:
    for item in path.rglob('*') if path.is_dir() else [path]:
        if item.is_symlink():
            raise SystemExit(f'Unexpected link {item}')
        if not item.is_file() or any(part.startswith('.') for part in item.parts):
            continue
        if (project.startswith('forum-candidate-') and item == path and item.is_relative_to('zhongkao/github')
                and item.suffix in ('.php', '.js')):
            files.add(item)
        elif (item in (Path('Docs/100-site-posts.jsonl'), Path('zhongkao/includes/local_checkout.php'),
                     Path('zhongkao/includes/user_registration.php'), Path('docker/site-pool/web.conf'))
                or (item.parts[0] == 'docker' or item.parent == work / 'legacy') and item.suffix in ('.php', '.sql')):
            files.add(item)
with tarfile.open(work / 'inputs.tar', 'w') as archive:
    for item in sorted(files):
        info = archive.gettarinfo(str(item))
        info.mode = 0o644
        with item.open('rb') as stream:
            archive.addfile(info, stream)
(work / 'inputs.yaml').write_text('\n'.join(yaml) + '\n')
