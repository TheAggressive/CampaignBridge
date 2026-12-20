import { strict as assert } from 'node:assert';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { REQUIRED_CHECKS } from './pr-policy-rules.mjs';

const ruleset = JSON.parse(
  readFileSync('.github/rulesets/release-branches.json', 'utf8')
);
const releaseConfig = JSON.parse(readFileSync('.releaserc.json', 'utf8'));
const ciWorkflow = readFileSync('.github/workflows/ci.yml', 'utf8');
const policyWorkflow = readFileSync('.github/workflows/pr-policy.yml', 'utf8');

test('ruleset required checks match the policy bootstrap guard', () => {
  const requiredRule = ruleset.rules.find(
    rule => rule.type === 'required_status_checks'
  );
  const contexts = requiredRule.parameters.required_status_checks.map(
    check => check.context
  );

  assert.deepEqual([...contexts].sort(), [...REQUIRED_CHECKS].sort());
});

test('release branch protection is active with no bypass actors', () => {
  assert.equal(ruleset.enforcement, 'active');
  assert.deepEqual(ruleset.bypass_actors, []);
  assert.deepEqual(ruleset.conditions.ref_name.include, ['refs/heads/master']);
  assert.ok(ruleset.rules.some(rule => rule.type === 'required_signatures'));
  assert.ok(ruleset.rules.some(rule => rule.type === 'pull_request'));
});

test('CodeQL enforcement blocks high-or-higher security findings', () => {
  const scanning = ruleset.rules.find(rule => rule.type === 'code_scanning');
  const [tool] = scanning.parameters.code_scanning_tools;

  assert.equal(tool.tool, 'CodeQL');
  assert.equal(tool.alerts_threshold, 'errors');
  assert.equal(tool.security_alerts_threshold, 'high_or_higher');
});

test('semantic-release does not push metadata through protected master', () => {
  assert.ok(releaseConfig.plugins.includes('@semantic-release/changelog'));
  assert.ok(releaseConfig.plugins.includes('@semantic-release/github'));
  assert.equal(releaseConfig.plugins.includes('@semantic-release/git'), false);
  assert.match(ciWorkflow, /version-sync:/u);
  assert.match(ciWorkflow, /sign-commits: true/u);
  assert.match(ciWorkflow, /gh pr merge "\$\{number\}" --auto --squash/u);
});

test('privileged PR policy jobs execute only protected base code', () => {
  assert.match(policyWorkflow, /pull_request_target:/u);
  assert.match(policyWorkflow, /workflow_run:/u);
  assert.match(policyWorkflow, /ref: master/u);
  assert.doesNotMatch(policyWorkflow, /ref: \$\{\{ github\.head_ref \}\}/u);
  assert.doesNotMatch(policyWorkflow, /pull\/\$\{\{/u);
});

test('workflow-run policy resolves the pull request without an Actions API lookup', () => {
  assert.match(
    policyWorkflow,
    /github\.event\.workflow_run\.pull_requests\[0\]\.number/u
  );
  assert.doesNotMatch(
    policyWorkflow,
    /actions\/runs\/\$\{WORKFLOW_RUN_ID\}\/pull_requests/u
  );
});

test('release packaging requires quality and every runtime test gate', () => {
  assert.match(
    ciWorkflow,
    /package:\s+[\s\S]*?needs: \[quality, build, phpunit, minimum-supported-wordpress, e2e\]/u
  );
  assert.match(ciWorkflow, /release:\s+[\s\S]*?needs: package/u);
  for (const gate of [
    'quality',
    'phpunit',
    'minimum-supported-wordpress',
    'build',
    'e2e',
    'package',
  ]) {
    assert.ok(ciWorkflow.includes(`needs.${gate}.result != 'success'`), gate);
  }
});

test('CI executes JavaScript tests as part of the required quality job', () => {
  const quality = ciWorkflow.slice(
    ciWorkflow.indexOf('\n  quality:'),
    ciWorkflow.indexOf('\n  phpunit:')
  );
  assert.match(quality, /pnpm test:js/u);
});

test('browser shards run the entire suite independently and retain their diagnostics', () => {
  const e2e = ciWorkflow.slice(
    ciWorkflow.indexOf('\n  e2e:'),
    ciWorkflow.indexOf('\n  package:')
  );
  assert.match(e2e, /fail-fast: false/u);
  assert.match(e2e, /shard: \[1, 2\]/u);
  assert.match(e2e, /SHARD_INDEX: \$\{\{ matrix\.shard \}\}/u);
  assert.match(e2e, /SHARD_TOTAL: \$\{\{ strategy\.job-total \}\}/u);
  assert.match(
    e2e,
    /run: pnpm test:e2e:ci --shard="\$SHARD_INDEX\/\$SHARD_TOTAL" --workers=1\s*$/mu
  );
  assert.match(e2e, /name: browser-e2e-\$\{\{ matrix\.shard \}\}/u);
});

test('CI exercises the declared minimum WordPress and PHP versions', () => {
  assert.match(ciWorkflow, /minimum-supported-wordpress:/u);
  assert.match(ciWorkflow, /php-version: '8\.4'/u);
  assert.match(ciWorkflow, /CB_TESTS_WP_VERSION: '7\.1'/u);
  assert.match(
    ciWorkflow,
    /needs\.minimum-supported-wordpress\.result != 'success'/u
  );
});
