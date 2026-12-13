#!/usr/bin/env bash
# Tests the "Decide what to do" step of .github/workflows/deploy-wordpress-org.yml (which runs, in which mode).
# Usage: bash tests/deploy/workflow-plan-tests.sh   (from the repository root)
set -u
PLAN="$(mktemp)"
awk '/- name: Decide what to do/{f=1} f&&/^        run: \|/{r=1;next} r&&/^      - name:/{exit} r{sub(/^          /,""); print}' .github/workflows/deploy-wordpress-org.yml > "${PLAN}"
pass=0; fail=0
p() { # expected-exit expected-mode env...
  local want="$1" wmode="$2"; shift 2
  out=$(mktemp); sum=$(mktemp)
  env -i PATH="$PATH" GITHUB_OUTPUT="$out" GITHUB_STEP_SUMMARY="$sum" "$@" bash "${PLAN}" > /dev/null 2>&1; rc=$?
  mode=$(sed -n 's/^mode=//p' "$out")
  if { [ "$want" = 0 ] && [ $rc = 0 ] && [ "$mode" = "$wmode" ]; } || { [ "$want" = 1 ] && [ $rc != 0 ]; }; then pass=$((pass+1)); echo "  PASS  $*  -> rc=$rc mode=$mode"; else fail=$((fail+1)); echo "  FAIL  $*  -> rc=$rc mode=$mode"; fi
}
M=EVENT=workflow_dispatch
p 0 dry-run      $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=dry-run
p 0 deploy       $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=deploy IN_CONFIRM=1.0.0
p 1 x            $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=deploy IN_CONFIRM=
p 1 x            $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=deploy IN_CONFIRM=1.0.1
p 1 x            $M REF=refs/heads/feature IN_TAG=v1.0.0 IN_MODE=dry-run
p 1 x            $M REF=refs/heads/main IN_TAG=v1.0.1-rc1 IN_MODE=dry-run
p 1 x            $M REF=refs/heads/main IN_TAG='v1.0.0;rm' IN_MODE=deploy IN_CONFIRM=1.0.0
p 0 assets-dry-run $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=assets-dry-run
p 0 assets-only  $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=assets-only IN_CONFIRM=assets
p 1 x            $M REF=refs/heads/main IN_TAG=v1.0.0 IN_MODE=assets-only IN_CONFIRM=1.0.0
W=EVENT=workflow_run
p 0 dry-run      $W RUN_TAG=v1.0.1 RUN_SHA=abc
p 0 deploy       $W RUN_TAG=v1.0.1 RUN_SHA=abc AUTO_DEPLOY=true
p 0 dry-run      $W RUN_TAG=v1.0.1 RUN_SHA=abc AUTO_DEPLOY=TRUE
p 0 skip         $W RUN_TAG=v1.0.1-rc1 RUN_SHA=abc AUTO_DEPLOY=true
p 0 skip         $W RUN_TAG=main RUN_SHA=abc AUTO_DEPLOY=true
echo; echo "Workflow plan tests: ${pass} passed, ${fail} failed"
[ "${fail}" = 0 ]
