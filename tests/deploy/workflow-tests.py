#!/usr/bin/env python3
"""Offline tests for the release pipeline (.github/workflows/release.yml + deploy-wordpress-org.yml).

Checks, without GitHub, tags or deployments:
  * which events and refs start the Release workflow (GitHub filter-pattern semantics for on.push.tags);
  * the Release "Validate tag" step: stable vs pre-release, invalid tags rejected;
  * the expected outcome per tag: nothing / GitHub pre-release / GitHub release + WordPress.org deployment;
  * the deploy workflow's "Decide what to do" step for manual runs and for the call from Release;
  * structure: triggers, job wiring, secrets only where needed, permissions, actions pinned to commit SHAs.

The two run: blocks are extracted from the workflow files and executed with bash.
Usage (repository root): python3 tests/deploy/workflow-tests.py      Needs: python3 + PyYAML, bash.
"""
import os
import re
import subprocess
import sys
import tempfile

import yaml

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
WF = os.path.join(ROOT, '.github', 'workflows')
RELEASE_FILE = os.path.join(WF, 'release.yml')
DEPLOY_FILE = os.path.join(WF, 'deploy-wordpress-org.yml')

passed = 0
failed = 0


def check(name, ok, detail=''):
    global passed, failed
    if ok:
        passed += 1
        print('  PASS  ' + name)
    else:
        failed += 1
        print('  FAIL  ' + name + ('  -> ' + detail if detail else ''))


def load(path):
    with open(path, encoding='utf-8') as fh:
        data = yaml.safe_load(fh)
    data['on'] = data.pop(True, data.get('on'))  # YAML 1.1 reads the key "on" as True.
    return data


def step(workflow, job, name):
    for s in workflow['jobs'][job]['steps']:
        if s.get('name') == name:
            return s
    raise KeyError(name)


def filter_regex(pattern):
    """GitHub filter pattern -> regex: * (no /), ** (anything), + and ? quantifiers, [..] classes, rest literal."""
    out, i = '', 0
    while i < len(pattern):
        c = pattern[i]
        if pattern.startswith('**', i):
            out, i = out + '.*', i + 2
            continue
        if c == '*':
            out += '[^/]*'
        elif c in '+?':
            out += c
        elif c == '[':
            j = pattern.index(']', i)
            out, i = out + pattern[i:j + 1], j + 1
            continue
        else:
            out += re.escape(c)
        i += 1
    return re.compile('^' + out + '$')


def run_step(script, env):
    """Runs a step's run: block with bash; returns (exit code, outputs dict)."""
    with tempfile.TemporaryDirectory() as tmp:
        path = os.path.join(tmp, 'step.sh')
        out = os.path.join(tmp, 'out')
        with open(path, 'w', encoding='utf-8', newline='\n') as fh:
            fh.write(script)
        open(out, 'w').close()
        full = {'PATH': os.environ['PATH'], 'GITHUB_OUTPUT': out, 'GITHUB_STEP_SUMMARY': os.path.join(tmp, 'sum')}
        if 'SYSTEMROOT' in os.environ:
            full['SYSTEMROOT'] = os.environ['SYSTEMROOT']
        full.update(env)
        rc = subprocess.run(['bash', '-e', path], env=full, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode
        with open(out, encoding='utf-8') as fh:
            outputs = dict(line.rstrip('\n').split('=', 1) for line in fh if '=' in line)
    return rc, outputs


release = load(RELEASE_FILE)
deploy = load(DEPLOY_FILE)

# --- 1. Triggers ------------------------------------------------------------------------------------------------
print('Triggers')
check('Release: only on.push', list(release['on']) == ['push'], str(list(release['on'])))
check('Release: push filters tags only (no branches, paths)', list(release['on']['push']) == ['tags'],
      str(list(release['on']['push'])))
check('Deploy: only workflow_call + workflow_dispatch', sorted(deploy['on']) == ['workflow_call', 'workflow_dispatch'],
      str(sorted(deploy['on'])))
for f in sorted(os.listdir(WF)):
    w = load(os.path.join(WF, f))
    bad = {'pull_request', 'pull_request_target', 'workflow_run', 'schedule', 'release'} & set(w['on'] or {})
    branches = isinstance(w['on'], dict) and isinstance(w['on'].get('push'), dict) and \
        any(k.startswith('branches') for k in w['on']['push'])
    check(f + ': no PR, branch, schedule, release or workflow_run trigger', not bad and not branches, str(bad))

TAG_FILTERS = [filter_regex(p) for p in release['on']['push']['tags']]
VALIDATE = step(release, 'release', 'Validate tag')['run']


def outcome(ref):
    """What a push of this ref does: none / invalid / prerelease / stable(+deploy)."""
    if not ref.startswith('refs/tags/'):
        return 'none'  # Branch push: Release has no branch filter, so it never starts.
    tag = ref[len('refs/tags/'):]
    if not any(r.match(tag) for r in TAG_FILTERS):
        return 'none'
    rc, out = run_step(VALIDATE, {'TAG': tag})
    if rc != 0:
        return 'invalid'
    return 'prerelease' if out.get('prerelease') == 'true' else 'stable'


print('Tag push -> outcome  (stable = GitHub release, then WordPress.org; prerelease = GitHub pre-release only)')
CASES = {
    'refs/heads/main': 'none',
    'refs/heads/feature/x': 'none',
    'refs/tags/v1.1.0': 'stable',
    'refs/tags/v10.20.30': 'stable',
    'refs/tags/v1.1.0-alpha1': 'prerelease',
    'refs/tags/v1.1.0-alpha.2': 'prerelease',
    'refs/tags/v1.1.0-beta1': 'prerelease',
    'refs/tags/v1.1.0-beta.3': 'prerelease',
    'refs/tags/v1.1.0-rc1': 'prerelease',
    'refs/tags/v1.1.0-rc.2': 'prerelease',
    'refs/tags/v1.1.0-rc': 'invalid',       # Matches the filter, rejected by validation: nothing is published.
    'refs/tags/v1.1.0-beta': 'invalid',
    'refs/tags/v1.1.0-betaX': 'invalid',
    'refs/tags/v1.1.0-rc1-hotfix': 'invalid',
    'refs/tags/1.1.0': 'none',              # No "v": not a release tag.
    'refs/tags/v1.1': 'none',
    'refs/tags/v1.1.0-dev1': 'none',
    'refs/tags/v1.1.0.1': 'none',
    'refs/tags/release-1.1.0': 'none',
}
for ref, want in CASES.items():
    got = outcome(ref)
    check('%-28s -> %s' % (ref, want), got == want, got)

rc, out = run_step(VALIDATE, {'TAG': 'v1.1.0-beta.3'})
check('Validate: v1.1.0-beta.3 -> version 1.1.0, asset name 1.1.0-beta.3',
      rc == 0 and out.get('version') == '1.1.0' and out.get('bare') == '1.1.0-beta.3', str(out))

# --- 2. Job wiring ----------------------------------------------------------------------------------------------
print('Release jobs')
rj, wj = release['jobs']['release'], release['jobs']['wordpress-org']
check('Workflow permissions empty; release job contents: write only', release.get('permissions') == {} and
      rj.get('permissions') == {'contents': 'write'}, str(rj.get('permissions')))
check('WordPress.org job needs the release job', wj.get('needs') == 'release')
check('WordPress.org job only for stable tags', wj.get('if') == "needs.release.outputs.prerelease == 'false'", wj.get('if'))
check('WordPress.org job calls the local deploy workflow', wj.get('uses') == './.github/workflows/deploy-wordpress-org.yml')
check('WordPress.org job: contents: read', wj.get('permissions') == {'contents': 'read'})
check('WordPress.org job passes exactly the two SVN secrets', sorted(wj.get('secrets', {})) == ['SVN_PASSWORD', 'SVN_USERNAME'])
check('Release job never references the SVN secrets', 'SVN_' not in yaml.safe_dump(rj))
check('Release job exposes tag and prerelease', sorted(rj.get('outputs', {})) == ['prerelease', 'tag'])
pub = step(release, 'release', 'Publish GitHub release')['run']
check('Pre-release published with --prerelease --latest=false', re.search(r'--prerelease --latest=false', pub) is not None)
check('No --clobber / delete (published releases never replaced)', '--clobber' not in pub and 'delete' not in pub)

print('Deploy jobs')
check('Deploy workflow permissions: contents: read', deploy.get('permissions') == {'contents': 'read'})
svn = deploy['jobs']['svn']
check('SVN job serialised (concurrency wordpress-org-svn, no cancel)',
      svn.get('concurrency') == {'group': 'wordpress-org-svn', 'cancel-in-progress': False}, str(svn.get('concurrency')))
check('workflow_call requires tag + both secrets', sorted(deploy['on']['workflow_call']['inputs']) == ['tag'] and
      all(v.get('required') for v in deploy['on']['workflow_call']['secrets'].values()))
secret_uses = [(job, s.get('name'), k, v) for job, j in deploy['jobs'].items() for s in j['steps']
               for k, v in (s.get('env') or {}).items() if 'secrets.' in str(v)]
check('Secrets used in exactly one step (SVN commit step)', len({(j, n) for j, n, _, _ in secret_uses}) == 1, str(secret_uses))
check('Secrets only in deploy / assets-only mode', all(
    "needs.prepare.outputs.mode == 'deploy' || needs.prepare.outputs.mode == 'assets-only'" in v for _, _, _, v in secret_uses))

uses = re.findall(r'uses:\s*(\S+)', open(RELEASE_FILE, encoding='utf-8').read() + open(DEPLOY_FILE, encoding='utf-8').read())
external = [u for u in uses if not u.startswith('./')]
check('Third-party actions pinned to commit SHAs (%d)' % len(external),
      external and all(re.fullmatch(r'[\w.-]+/[\w.-]+@[0-9a-f]{40}', u) for u in external), str(external))

# --- 3. Deploy "Decide what to do" ------------------------------------------------------------------------------
print('Deploy plan (manual runs and the call from Release)')
PLAN = step(deploy, 'prepare', 'Decide what to do')['run']
D = {'EVENT': 'workflow_dispatch', 'REF': 'refs/heads/main', 'RUN_SHA': 'f' * 40}
C = {'EVENT': 'push', 'RUN_SHA': 'a' * 40}
PLANS = [
    ('manual dry-run v1.0.0', dict(D, IN_TAG='v1.0.0', IN_MODE='dry-run'), 'dry-run', ''),
    ('manual deploy, confirmed', dict(D, IN_TAG='v1.0.0', IN_MODE='deploy', IN_CONFIRM='1.0.0'), 'deploy', ''),
    ('manual deploy, no confirm', dict(D, IN_TAG='v1.0.0', IN_MODE='deploy'), None, None),
    ('manual deploy, wrong confirm', dict(D, IN_TAG='v1.0.0', IN_MODE='deploy', IN_CONFIRM='1.0.1'), None, None),
    ('manual run from another branch', dict(D, REF='refs/heads/feature', IN_TAG='v1.0.0', IN_MODE='dry-run'), None, None),
    ('manual dry-run of a pre-release', dict(D, IN_TAG='v1.1.0-rc1', IN_MODE='dry-run'), None, None),
    ('manual deploy of a pre-release', dict(D, IN_TAG='v1.1.0-beta1', IN_MODE='deploy', IN_CONFIRM='1.1.0'), None, None),
    ('manual tag without v', dict(D, IN_TAG='1.0.0', IN_MODE='dry-run'), None, None),
    ('manual injection attempt', dict(D, IN_TAG='v1.0.0;rm -rf /', IN_MODE='deploy', IN_CONFIRM='1.0.0'), None, None),
    ('manual unknown mode', dict(D, IN_TAG='v1.0.0', IN_MODE='commit'), None, None),
    ('manual assets-dry-run', dict(D, IN_TAG='v1.0.0', IN_MODE='assets-dry-run'), 'assets-dry-run', ''),
    ('manual assets-only, confirmed', dict(D, IN_TAG='v1.0.0', IN_MODE='assets-only', IN_CONFIRM='assets'), 'assets-only', ''),
    ('manual assets-only, wrong confirm', dict(D, IN_TAG='v1.0.0', IN_MODE='assets-only', IN_CONFIRM='1.0.0'), None, None),
    ('call: stable tag push', dict(C, REF='refs/tags/v1.1.0', IN_TAG='v1.1.0'), 'deploy', 'a' * 40),
    ('call: mode input ignored, still deploy', dict(C, REF='refs/tags/v1.1.0', IN_TAG='v1.1.0', IN_MODE='assets-only'), 'deploy', 'a' * 40),
    ('call: pre-release tag', dict(C, REF='refs/tags/v1.1.0-rc1', IN_TAG='v1.1.0-rc1'), None, None),
    ('call: tag differs from the pushed ref', dict(C, REF='refs/tags/v1.1.0', IN_TAG='v1.0.0'), None, None),
    ('call: from a branch push', dict(C, REF='refs/heads/main', IN_TAG='v1.1.0'), None, None),
    ('call: from a pull request', dict(C, EVENT='pull_request', REF='refs/tags/v1.1.0', IN_TAG='v1.1.0'), None, None),
]
for name, env, want_mode, want_sha in PLANS:
    rc, out = run_step(PLAN, env)
    if want_mode is None:
        check(name + ' -> refused', rc != 0, 'rc=%d %s' % (rc, out))
    else:
        ok = rc == 0 and out.get('mode') == want_mode and out.get('sha', '') == want_sha
        check('%s -> %s' % (name, want_mode), ok, 'rc=%d %s' % (rc, out))

print('\nWorkflow tests: %d passed, %d failed' % (passed, failed))
sys.exit(1 if failed else 0)
