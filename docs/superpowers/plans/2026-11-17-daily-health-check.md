# 每日巡檢 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Once a day, run a read-only health script on every SSM-managed machine and collect WAF numbers. Judge anomalies against each subject's own 7-day baseline plus hard rules. Push a LINE digest to the 影子 group only when something is abnormal, and show everything on a new admin page.

**Architecture:** This mirrors the existing disk collector: `SsmGateway` → collector → Eloquent rows → `SyncRun`. A pure `HealthEvaluator` turns each check's metrics plus its history into `Finding`s, which are stored on the row. A `server-health` alert rule raises Insights for critical findings only. Two catch-up commands run every 10 minutes and act at most once per day. One collects after 06:30; the other sends the digest from 08:00 to 12:00.

**Tech Stack:** Laravel 13 / PHP 8.5, Filament 5, Pest, aws/aws-sdk-php ^3.398 (Ssm, Ec2, WAFV2, CloudWatch, CloudWatchLogs), bash on target hosts.

**Spec:** `docs/superpowers/specs/2026-11-17-daily-health-check-design.md`. Read it first. Section references (§) below point to it.

## Global Constraints

- Everything that touches AWS or a host is **read-only**. The only Run Command comment allowed is `infolink: daily health check (read-only)`.
- The script runs under `nice -n 19 ionice -c3`. SendCommand uses `TimeoutSeconds 120` and `executionTimeout 60`. Output must stay under 24,000 chars: each category returns at most 5 samples of at most 200 chars.
- Read script output with **`GetCommandInvocation`**, one call per instance. `ListCommandInvocations --details` truncates output at about 2,500 chars.
- **The LINE group digest never contains raw log text**, only counts, names, IPs and URIs. Samples are redacted before they are stored (§5.3).
- Push to the group only when there is at least one warning or critical finding. A failed check goes to the personal `LINE_USER_ID` only. Nothing is pushed after 12:00 Asia/Taipei.
- Default thresholds (§5.5): multiplier 3, critical multiplier 10. Floors: journal 50, kernel 1, ssh_fail 200, nginx_5xx 100, docker_dies 3, waf_blocked 1000. Baseline is the mean of the last 7 successful checks; baselines are skipped with fewer than 3. WAF allowed is flagged at ≥ 3× baseline or < 30% of baseline. Memory+swap is flagged at ≥ 90%. Reboot-required becomes a notice after 14 days.
- SSH allowlist: `211.72.1.43/32`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`.
- Retention is 90 days for both new tables.
- UI copy and log text are in Traditional Chinese, matching existing pages.
- Tests run only via `docker compose exec -T app php vendor/bin/pest` (sqlite `:memory:`). Never point tests at the real DB (docker-test-db-safety memory). Tests never call AWS: mock `SsmGateway` / `WafGateway`, or use the SDK `MockHandler`.
- After changing app code, run `docker compose restart queue scheduler` before verifying on real data.

## Review Focus

1. **A host with no docker, no nginx, no sshd entries, or Amazon Linux without `needs-restarting`.** The script must emit `null` for that key and still print valid JSON, and the parser must accept it. Covered: Task 2 test `parses a minimal host with every optional key null`.
2. **Truncated or garbage output** (for example SSM cut it off, or a non-JSON MOTD line came first). The check must be stored as status `unreachable` with the error, not crash the whole run. Covered: Task 4 test `stores a check with unparseable output as unreachable and keeps going`.
3. **A brand-new server with no history**, which happens on the first run for all 18. There must be no baseline findings, only hard rules. Covered: Task 6 test `skips baseline comparison with fewer than 3 prior checks`.
4. **The Mac wakes at 11:55 or 13:00.** The check runs; the digest goes out only before 12:00, and only once. Covered: Task 8 tests `does not send after noon` and `sends at most once per day`.
5. **A secret printed in a log line**, for example `jwtSecret=abc…` or a 40-char hex token. It must never reach the DB unredacted. Covered: Task 2 test `redacts secrets in every sample field`.

---

### Task 1: Generic SSM script runner with full output

**Files:**
- Modify: `app/Domain/Infra/SsmGateway.php`
- Test: `tests/Feature/Domain/Infra/SsmGatewayTest.php` (new)

**Interfaces:**
- Produces:
  - `SsmGateway::runScript(string $account, string $region, string $document, string $script, array $instanceIds, string $comment, int $executionTimeout = 60, int $waitSeconds = 120): array<string, array{status:string, output:string, error:string}>`, keyed by instance id. It polls `ListCommandInvocations` (no Details) until each instance reaches a status in `TERMINAL_STATUSES` or the wait ends. For each `Success`/`Failed` instance it calls `GetCommandInvocation` and takes `StandardOutputContent` / `StandardErrorContent`. Instances that are not done come back as `Pending`.
  - `instances()` rows gain `'state' => ?string` (EC2 `State.Name`, e.g. `running`/`stopped`; null for non-EC2 `mi-` nodes).
  - Clients come from a protected `client(string $class, string $account, string $region)` factory, so tests can inject a `MockHandler`.
- `runDiskCommand` keeps its signature and behaviour; it may delegate to `runScript`.

- [ ] **Step 1: Write failing tests** using the AWS SDK `Aws\MockHandler` (subclass the gateway in the test to override `client()`):
  - `runScript returns full stdout from GetCommandInvocation`: queue SendCommand → `{Command:{CommandId:'c1'}}`, ListCommandInvocations → `[{InstanceId:'i-a',Status:'Success'}]`, GetCommandInvocation → `{Status:'Success', StandardOutputContent: str_repeat('x', 10000)}`. Assert `strlen($result['i-a']['output']) === 10000`.
  - `runScript marks unfinished instances Pending`: ListCommandInvocations keeps returning `InProgress` and `waitSeconds` is 0. Assert `['i-a' => ['status' => 'Pending', 'output' => '', 'error' => '等待逾時']]`.
  - `instances include ec2 state`: DescribeInstanceInformation lists `i-a`, DescribeInstances returns State `stopped`. Assert `$rows[0]['state'] === 'stopped'`.
  - Use `Sleep::fake()` so the tests don't sleep.
- [ ] **Step 2: Run** `docker compose exec -T app php vendor/bin/pest tests/Feature/Domain/Infra/SsmGatewayTest.php`. Expected: FAIL (method missing).
- [ ] **Step 3: Implement** `runScript`, `client()` and the `state` field. Chunk instance ids by `MAX_TARGETS_PER_COMMAND`.
- [ ] **Step 4: Run** the same file plus `tests/Feature/Domain/Infra/ServerDiskCollectorTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "SsmGateway: generic runScript with full output and EC2 state"`

---

### Task 2: Health script, output parser, redactor

**Files:**
- Create: `scripts/health/linux-health.sh`
- Create: `app/Domain/Infra/Health/Redactor.php`
- Create: `app/Domain/Infra/Health/HealthOutputParser.php`
- Test: `tests/Feature/Domain/Infra/Health/HealthOutputParserTest.php`
- Test fixtures: `tests/Fixtures/health/ubuntu-full.json`, `tests/Fixtures/health/minimal.json`

**Interfaces:**
- Produces the **metrics shape**. The script prints exactly one JSON line, the last line of stdout, with these keys; any key may be `null`:
  ```
  journal_err:     {count:int, top:[{msg:string, n:int}]}          // ≤5, msg ≤200, digits/PIDs stripped for grouping
  oom:             {count:int, procs:[string]}
  kernel_err:      {count:int, samples:[string]}                  // I/O error, EXT4/XFS error, segfault, hung task
  ssh_fail:        {count:int, top_ips:[{ip:string, n:int}]}
  ssh_login:       [{user:string, ip:string, n:int}]               // Accepted publickey|password, deduped
  docker:          [{name:string, state:string, health:?string, dies:int}]
  nginx_5xx:       {count:int, top_uris:[{uri:string, n:int}]}     // host /var/log/nginx/access*.log, last 24h
  failed_units:    [string]
  reboot_required: {required:bool, since_days:?int}              // mtime of /var/run/reboot-required; AL: needs-restarting -r
  snapshot:        {uptime_days:float, load:[float,float,float], mem_pct:float, swap_pct:float}
  ```
- `Redactor::redact(string $text): string` replaces `(secret|password|passwd|token|key|authorization|jwt)\s*[:=]\s*\S+` (case-insensitive; keeps the key name, replaces the value with `***`) and any base64/hex run of ≥ 32 chars with `***`.
- `HealthOutputParser::parse(string $stdout): array`. It takes the last line that starts with `{`, `json_decode`s it, fills missing keys with `null`, and runs `Redactor` over `journal_err.top[].msg`, `kernel_err.samples[]` and `nginx_5xx.top_uris[].uri`. It throws `App\Domain\Infra\Health\UnparseableOutput` (extends `RuntimeException`) when there is no JSON line.
- `HealthOutputParser::SCRIPT_PATH = 'scripts/health/linux-health.sh'`. The collector reads it with `base_path()`.

- [ ] **Step 1: Write failing tests**:
  - `parses a full ubuntu output`: from the fixture; assert `ssh_fail.count`, `docker[0].dies` and `snapshot.mem_pct` equal the fixture values.
  - `parses a minimal host with every optional key null`: the fixture has only `snapshot`; assert every other key exists and is `null`.
  - `ignores noise before the json line`: `"Welcome\n".json`. Parses.
  - `throws on output without json`: `expect(fn () => $parser->parse('bash: error'))->toThrow(UnparseableOutput::class)`.
  - `redacts secrets in every sample field`: `journal_err.top[0].msg = 'jwtSecret=abc123 boot'` → `'jwtSecret=*** boot'`; `kernel_err.samples[0]` holds a 40-char hex string → contains `***` and not the hex; `Authorization: Bearer xyz` → `Authorization: ***`.
- [ ] **Step 2: Run** the test. Expected: FAIL.
- [ ] **Step 3: Implement** `Redactor`, `HealthOutputParser` and `UnparseableOutput`.
- [ ] **Step 4: Write `scripts/health/linux-health.sh`**, which outputs the metrics shape above. Requirements: `#!/bin/bash`, no `set -e`; each section is a function whose failure yields `null`; JSON is built with `printf`/`awk` (no jq/python) with proper escaping of `"` and `\`; time window is `--since "-24 hours"` or the equivalent. The caller wraps it in `nice -n 19 ionice -c3 bash -s`, so the script itself does not re-nice. Check it locally: `bash -n scripts/health/linux-health.sh` (syntax only; the real run happens in Task 11).
- [ ] **Step 5: Run** the parser tests. Expected: PASS.
- [ ] **Step 6: Commit** `git commit -m "Health check: linux script, output parser, redactor"`

---

### Task 3: Schema, models, enums, config

**Files:**
- Create: `database/migrations/2026_11_17_100000_create_health_check_tables.php`
- Create: `app/Models/ServerHealthCheck.php`, `app/Models/WafDailyStat.php`, plus factories `database/factories/ServerHealthCheckFactory.php` and `WafDailyStatFactory.php`
- Create: `app/Enums/HealthStatus.php`, `app/Enums/FindingLevel.php`
- Create: `app/Domain/Infra/Health/Finding.php`
- Modify: `app/Enums/SyncJob.php` (add `HealthCheck = 'health_check'` labelled `每日巡檢`, and `HealthDigest = 'health_digest'` labelled `巡檢摘要`; color `gray`)
- Modify: `app/Models/Server.php` (`healthChecks(): HasMany`)
- Modify: `config/infolink.php` (add the `health` block)
- Test: `tests/Feature/ModelFactoriesTest.php` (extend), `tests/Feature/Domain/Infra/Health/FindingTest.php`

**Interfaces:**
- `server_health_checks`: `id`, `server_id` FK cascade, `checked_at` timestamp, `status` string(16), `metrics` json nullable, `findings` json nullable, `error` text nullable, timestamps; index (`server_id`, `checked_at`). Use `json`, not `jsonb`.
- `waf_daily_stats`: `id`, `account` string(64), `scope` string(16) (`CLOUDFRONT`|`REGIONAL`), `region` string(32), `web_acl` string, `date` date, `allowed`/`blocked`/`counted` unsignedBigInteger default 0, `rules` json nullable (`[{rule, allowed, blocked, counted}]`), `top` json nullable (`{ips:[{ip,country,n}], countries:[{country,n}], uris:[{uri,n}], rules:[{rule,n}]}`), `findings` json nullable, `status` string(16), timestamps; unique (`account`, `web_acl`, `date`).
- `HealthStatus`: `Ok='ok'`, `Warning='warning'`, `Critical='critical'`, `Unreachable='unreachable'`, `Unsupported='unsupported'`, `Stopped='stopped'`. Implements `HasLabel`/`HasColor` (正常/注意/異常/無法巡檢/不支援/已停機; success/warning/danger/gray/gray/gray). Add `static fromFindings(array $findings): self`, which returns the worst level (critical > warning > ok; notice alone counts as ok).
- `FindingLevel`: `Notice='notice'`, `Warning='warning'`, `Critical='critical'`.
- `Finding` (final readonly): `string $key, FindingLevel $level, string $title, ?float $value = null, ?float $baseline = null, int $streakDays = 1`; `toArray(): array`; `static fromArray(array $a): self`.
- Casts: `metrics`/`findings`/`rules`/`top` → `array`; `checked_at` → datetime; `date` → date; `status` → `HealthStatus`.
- `config('infolink.health')` keys, copied from Global Constraints: `multiplier`, `critical_multiplier`, `floors` (map with the six keys above), `baseline_runs` 7, `baseline_min` 3, `waf_allowed_drop` 0.3, `memory_pct` 90, `reboot_notice_days` 14, `oom_critical` 3, `docker_dies` 3, `ssh_allowlist` (list of 4 CIDRs), `retention_days` 90, `collect_after` `'06:30'`, `digest_after` `'08:00'`, `digest_until` `'12:00'`, `max_attempts` 3, `blind_spots` `['特斯拉LOG','Tesla QRCode引導站','tesla-oauth-asg','asg-tesla-api','VPN']`.

- [ ] **Step 1: Write failing tests**: factories create valid rows; `Finding::fromArray($f->toArray()) == $f`; `HealthStatus::fromFindings([])` → Ok, `[notice]` → Ok, `[warning, critical]` → Critical.
- [ ] **Step 2: Run** them. Expected: FAIL.
- [ ] **Step 3: Implement** the migration, models, enums, `Finding` and config.
- [ ] **Step 4: Run** `docker compose exec -T app php vendor/bin/pest`. Expected: whole suite PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: tables, models, enums, config"`

---

### Task 4: ServerHealthCollector

**Files:**
- Create: `app/Domain/Infra/Health/ServerHealthCollector.php`
- Create: `app/Domain/Infra/ServerRegistry.php` (the server upsert and deactivate logic moved out of `ServerDiskCollector::collectTarget`)
- Modify: `app/Domain/Infra/ServerDiskCollector.php` (use `ServerRegistry`)
- Test: `tests/Feature/Domain/Infra/Health/ServerHealthCollectorTest.php`

**Interfaces:**
- Consumes: `SsmGateway::targets()`, `instances()` (with `state`), `runScript()`; `HealthOutputParser`; `HealthEvaluator::evaluateServer()` (Task 6; inject it, and in this task's tests use the real class or a mock that returns `[]`).
- `ServerRegistry::sync(string $account, string $region, array $nodes): Collection<string, Server>`, keyed by instance id. It upserts the rows and marks missing ones inactive (the current behaviour, moved).
- `ServerHealthCollector::collect(array $stats = []): array<string,int>`. It returns stats `servers, checked, warning, critical, unreachable, stopped, unsupported` and throws only when every target failed. Per target errors are collected and rethrown as a single `RuntimeException` that lists them **after** every target has been processed. The orchestrating command (Task 8) owns the `SyncRun`.
- Per server, one `ServerHealthCheck` row:
  - `state === 'stopped'`: status `Stopped`. If the previous check for that server was **not** `Stopped`, add warning finding `key 'stopped'`, title `機器已停機`, so status becomes `Warning`. Otherwise there are no findings.
  - Platform not Linux: `Unsupported`.
  - `ping_status !== 'Online'` while running: `Unreachable` plus warning finding `key 'unreachable'`, title `SSM 狀態 {ping_status}`.
  - Script result not `Success`, or parse throws: `Unreachable` plus warning finding `key 'unreachable'`, title `巡檢失敗：{status} {error}` (cut to 200 chars), with `error` stored.
  - Otherwise: `metrics` = parsed; `findings` = `evaluateServer($metrics, $history, $previousFindings)`; status = `HealthStatus::fromFindings`.
  - `$history`: `metrics` of the last `baseline_runs` checks for that server with `metrics` not null, newest first. `$previousFindings`: `findings` of the most recent check from a **previous Taipei date** (or `[]`).
- Script command sent: `"nice -n 19 ionice -c3 bash -s <<'INFOLINK_HEALTH'\n{script}\nINFOLINK_HEALTH"` with document `AWS-RunShellScript`.
- At the end, delete `server_health_checks` older than `retention_days`.

- [ ] **Step 1: Write failing tests** (mock `SsmGateway` the same way as `ServerDiskCollectorTest`):
  - `stores one check per server with status from findings`: one Online node with fixture output → status `Ok`, `metrics.snapshot` set.
  - `stores a check with unparseable output as unreachable and keeps going`: two nodes, the first returns `'garbage'`, the second the fixture → first is `Unreachable` with a `巡檢失敗` finding, second is `Ok`.
  - `flags a server that stopped since the last check but not one that was already stopped`: `i-new-stop` (previous check Ok) → `Warning` with key `stopped`; `i-clone` (previous check Stopped) → `Stopped`, findings `[]`.
  - `does not send the script to stopped, offline or windows nodes`: assert the `runScript` instance ids equal only the Online Linux running ids.
  - `prunes checks older than 90 days`.
- [ ] **Step 2: Run** them. Expected: FAIL.
- [ ] **Step 3: Implement** `ServerRegistry`, refactor `ServerDiskCollector`, then implement `ServerHealthCollector`.
- [ ] **Step 4: Run** the new tests plus `ServerDiskCollectorTest`. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: server collector"`

---

### Task 5: WAF gateway and collector

**Files:**
- Create: `app/Domain/Infra/Health/WafGateway.php`
- Create: `app/Domain/Infra/Health/WafCollector.php`
- Test: `tests/Feature/Domain/Infra/Health/WafCollectorTest.php`

**Interfaces:**
- `WafGateway` (same `client()` factory pattern as Task 1):
  - `webAcls(string $account): list<array{name:string, arn:string, scope:string, region:string, logGroup:?string}>`. It lists `CLOUDFRONT@us-east-1` and `REGIONAL@ap-northeast-1`; `logGroup` comes from `GetLoggingConfiguration` (a `NotFound`/`WAFNonexistentItemException` means null; keep only `arn:aws:logs:` destinations and turn them into the group name).
  - `dailyCounts(string $account, array $acl, CarbonImmutable $from, CarbonImmutable $to): array{allowed:int, blocked:int, counted:int, rules:list<array{rule:string, allowed:int, blocked:int, counted:int}>}`. It uses CloudWatch `GetMetricData`, namespace `AWS/WAFV2`, period 86400, stat Sum, metrics `AllowedRequests`/`BlockedRequests`/`CountedRequests`. ACL totals use dims `WebACL=<name>, Rule=ALL`; regional also has `Region=ap-northeast-1`. The rule list comes from `ListMetrics` filtered by the WebACL dimension. Call it in the ACL's region.
  - `topBlocked(string $account, array $acl, CarbonImmutable $from, CarbonImmutable $to): array` (the `top` shape from Task 3). It runs Logs Insights `StartQuery`/`GetQueryResults` in the ACL's region and polls for at most 60 s. On timeout it returns `null`. There are 4 queries filtered on `action = "BLOCK"`: top 10 `httpRequest.clientIp` (with `httpRequest.country`), top 10 country, top 10 `httpRequest.uri`, top 5 `terminatingRuleId`.
- `WafCollector::collect(string $account, CarbonImmutable $date): array<string,int>`. `$date` is a Taipei calendar day and the window is `[$date 00:00 Asia/Taipei, +1 day)`. It upserts one `WafDailyStat` per ACL (on `account, web_acl, date`); `top` is only for ACLs with a log group. Findings come from `HealthEvaluator::evaluateWaf()` (Task 6) with the previous 7 rows' `{allowed, blocked}` as history and the previous date's findings. It returns stats `acls, warning, critical` and prunes rows older than `retention_days`.

- [ ] **Step 1: Write failing tests** (mock `WafGateway`):
  - `upserts one row per acl and only queries logs for acls with logging`: two ACLs, only `tcsb-www` has `logGroup` → `topBlocked` called once, both rows exist.
  - `re-running the same date updates instead of duplicating`: collect twice → `WafDailyStat::count() === 2`.
  - `stores null top when logs insights times out`.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement** `WafGateway` and `WafCollector`. Also add one `MockHandler` test for `dailyCounts`, asserting the ACL total dims and sums are parsed.
- [ ] **Step 4: Run**. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: WAF collector"`

---

### Task 6: HealthEvaluator

**Files:**
- Create: `app/Domain/Infra/Health/HealthEvaluator.php`
- Test: `tests/Unit/Health/HealthEvaluatorTest.php` (or under Feature if config access needs the app; use `config()` overrides)

**Interfaces:**
- `evaluateServer(array $metrics, array $history, array $previousFindings): list<Finding>`
- `evaluateWaf(array $today /* {allowed, blocked} */, array $history /* list<{allowed, blocked}> */, array $previousFindings): list<Finding>`
- Baseline metrics and how each count is read from metrics: `journal_err.count` (key `journal`), `kernel_err.count` (`kernel`), `ssh_fail.count` (`ssh_fail`), `nginx_5xx.count` (`nginx_5xx`), `sum(docker[].dies)` (`docker_dies`); WAF uses `blocked` (`waf_blocked`) and `allowed`. A history entry where that metric is null is excluded from its mean.
- Baseline rule: if there are fewer than `baseline_min` usable history values, skip it. Otherwise warning when `value >= max(multiplier × mean, floor)`, critical when `value >= max(critical_multiplier × mean, floor)`. A mean of 0 is fine: the floor decides. Title: `{label} {value}（平時 {mean 取整}，{ratio 1 位小數}×）`; when the mean is 0, use `（平時 0）`.
- WAF allowed: warning `allowed_spike` when `≥ multiplier × mean` (no floor) and mean ≥ 100; warning `allowed_drop` when `< waf_allowed_drop × mean` and mean ≥ 100.
- Hard rules (key → level → title):
  - `oom`: count ≥ 1 → warning, ≥ `oom_critical` → critical. Title `OOM kill {n} 次（{procs 逗號}）`.
  - `kernel_io`: kernel_err.count ≥ 1 → **critical** (this replaces the `kernel` baseline finding; don't emit both). Title `kernel 錯誤 {n} 次`.
  - `ssh_login:{ip}`: any `ssh_login` IP outside `ssh_allowlist` (use `Symfony\Component\HttpFoundation\IpUtils::checkIp`) → critical. Title `非白名單 IP 登入 {user} ← {ip}`.
  - `container:{name}`: state `restarting`, health `unhealthy`, or dies ≥ `docker_dies` → warning. Title `容器 {name} {state/unhealthy/重啟 n 次}`.
  - `failed_units`: non-empty → warning. Title `failed 服務：{names}`.
  - `reboot`: required and since_days ≥ `reboot_notice_days` → notice. Title `待重開機 {n} 天`.
  - `memory`: `max(mem_pct, swap_pct) >= memory_pct` → warning. Title `記憶體 {mem}% / swap {swap}%`.
- Streak: `streakDays = previous finding with same key ? its streakDays + 1 : 1`.
- Output is ordered by level (critical, warning, notice), then key.

- [ ] **Step 1: Write failing tests** (one assertion focus each, with the exact numbers):
  - `skips baseline comparison with fewer than 3 prior checks`: journal 10,000 with 2 history entries → no `journal` finding.
  - `flags journal at 3x baseline above the floor`: history `[20,20,20]`, today 60 → warning (floor 50 ≤ 60 = 3×20); today 59 → none.
  - `floor wins over a tiny baseline`: history `[1,1,1]`, today 49 → none; today 50 → warning (50 ≥ max(3, 50)) and 50 ≥ max(10, 50) → **critical**. Assert critical. This pins the max(floor) semantics for both tiers.
  - `ssh login from allowlisted and private ips is fine, others are critical`: logins from `211.72.1.43`, `172.31.1.5`, `220.134.215.127` → exactly one finding, key `ssh_login:220.134.215.127`, critical.
  - `kernel errors are critical and not double reported`.
  - `oom escalates at 3`.
  - `container restarting, unhealthy or dying 3 times is a warning`.
  - `streak increments from yesterday's finding with the same key`: previous `[{key:'failed_units', streakDays:2}]` → 3.
  - `waf blocked spike, allowed spike and allowed drop`: history blocked `[1000,1000,1000]`, today 9,300 → warning; allowed history `[50000×3]`, today 10,000 → `allowed_drop`.
  - `all null metrics produce no findings`.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run**, plus Tasks 4–5 tests. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: evaluator (baselines, hard rules, streaks)"`

> Ordering note: Tasks 4 and 5 inject `HealthEvaluator`. Implement Task 6 **before** Tasks 4–5 if you execute strictly in order, or stub its two methods returning `[]` in Task 4 and fill them in here. Recommended order: 1, 2, 3, 6, 4, 5, 7, 8, 9, 10, 11.

---

### Task 7: `server-health` alert rule (critical → Insight)

**Files:**
- Create: `app/Domain/Alerts/Rules/ServerHealthRule.php`
- Modify: `app/Domain/Alerts/RuleEvaluator.php` (register the class), `database/seeders/AlertRuleSeeder.php` (add the rule)
- Test: `tests/Feature/Domain/Alerts/ServerHealthRuleTest.php`

**Interfaces:**
- Seeder entry: key `server-health`, name `每日巡檢異常`, description `每日巡檢的 critical 項目（OOM 多次、kernel 錯誤、非白名單 IP 登入、10 倍以上異常）；當天巡檢沒有再出現就自動結案。`, severity Critical, category Company, `title_template` `{subject}｜{title}`, `fingerprint_template` `health:{subject_id}:{key}`.
- `evaluate()` reads, per active server, its newest `ServerHealthCheck` with `checked_at` ≥ now − 36 h; per ACL, the newest `WafDailyStat` with `date` ≥ today − 2. It emits one `Firing` per finding with level `critical`. Vars: `subject` = server label / ACL name, `subject_id` = instance id / `waf:{web_acl}`, `key`, `title`. The body lists the account, check time, value vs baseline, and a link line `明細：後台「維運 → 每日巡檢」`.
- Resolution: existing evaluator behaviour (fingerprints owned by the rule and not fired are resolved).

- [ ] **Step 1: Write failing tests**:
  - `raises an insight per critical finding only`: a check with one critical and one warning finding → one Insight, fingerprint `health:i-scm:ssh_login:1.2.3.4`, severity Critical, title `scm｜非白名單 IP 登入 ubuntu ← 1.2.3.4`.
  - `resolves when the next check no longer has the finding`.
  - `ignores checks older than 36 hours`.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement** the rule, register it, add the seeder entry.
- [ ] **Step 4: Run**. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: server-health alert rule"`

---

### Task 8: Orchestrating commands with once-a-day catch-up

**Files:**
- Create: `app/Console/Commands/RunHealthCheck.php` (`infolink:health-check {--force}`)
- Create: `app/Domain/Infra/Health/HealthCheckRunner.php`
- Modify: `routes/console.php`
- Test: `tests/Feature/Domain/Infra/Health/HealthCheckRunnerTest.php`

**Interfaces:**
- `HealthCheckRunner::shouldRun(CarbonImmutable $now): bool`. Returns true when the Taipei local time ≥ `collect_after`, there is no `SyncRun` with job `HealthCheck`, status Ok, started on today's Taipei date, and fewer than `max_attempts` HealthCheck runs were started today.
- `HealthCheckRunner::run(): SyncRun`. Creates a `SyncRun` (job `HealthCheck`), runs `ServerHealthCollector::collect()`, then `WafCollector::collect($account, yesterday Taipei)` for each distinct account in `SsmGateway::targets()`, then `RuleEvaluator::evaluate('server-health')`. It merges the stats (WAF stats prefixed `waf_`). Status is Ok unless a collector threw; failures go to the `error` column, and every stage is attempted anyway.
- The command calls `run()` when `--force` or `shouldRun(now())`; otherwise it prints `今日已巡檢` and exits 0.
- Schedule: `Schedule::command('infolink:health-check')->everyTenMinutes()->between('06:30', '23:59')->withoutOverlapping(30);` The app timezone is already Asia/Taipei (`APP_TIMEZONE`), so no `->timezone()` is needed.

- [ ] **Step 1: Write failing tests** (`$this->travelTo(...)` in Asia/Taipei):
  - `does not run before 06:30`.
  - `runs once after 06:30 and not again after success`.
  - `retries after a failure up to 3 attempts`.
  - `run records stats from servers and waf and evaluates the rule` (mock both collectors; assert `SyncRun` stats keys and that `server-health` was evaluated, e.g. by an Insight appearing from a seeded critical check).
  - `one failing stage still runs the others and marks the run failed`.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement** the runner, command and schedule.
- [ ] **Step 4: Run**. Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: daily runner with catch-up"`

---

### Task 9: LINE group target and the digest

**Files:**
- Modify: `config/services.php` (`'group_id' => env('LINE_GROUP_ID')` in the `line` block), `app/Domain/Notify/LineMessenger.php` (`push(string $text, ?string $to = null)`; `$to ?? user_id`), `app/Domain/Notify/Notifier.php` (`sendLine(..., ?string $to = null)`, stored in the log payload as `to`)
- Create: `app/Domain/Infra/Health/HealthDigest.php`
- Create: `app/Console/Commands/SendHealthDigest.php` (`infolink:health-digest {--force}`)
- Modify: `routes/console.php`, `.env.example` (`LINE_GROUP_ID=`)
- Test: `tests/Feature/Domain/Infra/Health/HealthDigestTest.php`, extend the LineMessenger test if one exists

**Interfaces:**
- `HealthDigest::build(CarbonImmutable $date): ?string` (`$date` is the Taipei date of the check). It returns `null` when no check row or WAF row for that date has a warning or critical finding. Otherwise it returns the text in this exact format (from §5.6):
  ```
  ⚠️ 每日巡檢 {m/d}：{n} 台機器（{x} 台異常）、{k} 個 WAF（{y} 個異常）

  🔴 新
  • {subject}｜{title}
  🟡 新
  • {subject}｜{title}
  ⏳ 持續
  • {subject}｜{title}（持續 {streak} 天）

  明細：{APP_URL}/admin/health-checks
  ```
  "新" means streakDays = 1; "持續" means > 1, and that section mixes levels with critical first. Empty sections are omitted. At most 10 bullets in total, with `• 另有 {r} 項` after them. Notice findings are excluded. "機器" counts exclude `Stopped` checks that have no findings. It uses the newest check per server on that date. Only `title` goes in; never metrics samples.
- `HealthDigest::failureText(SyncRun $run): string` → `❌ 今日巡檢失敗：{error 前 300 字}`.
- Command logic (`SendHealthDigest`): do nothing unless Taipei time is in [`digest_after`, `digest_until`) (`--force` bypasses the window). Also do nothing if a `SyncRun` with job `HealthDigest` already started today. Otherwise take today's newest `HealthCheck` SyncRun; if there is none, exit and record nothing (the next tick may find one). Then create a `SyncRun` (job `HealthDigest`):
  - Check failed: `Notifier::sendLine(failureText)` to the personal user.
  - Otherwise: `$text = build(today)`. If it is null, stats `{sent: 0}`. Otherwise `Notifier::sendLine($text, to: config('services.line.group_id') ?: null)`. When the group id is empty, it falls back to personal and logs a warning `LINE_GROUP_ID 未設定，巡檢摘要改送個人`.
- Schedule: `Schedule::command('infolink:health-digest')->everyTenMinutes()->between('08:00', '12:00')->withoutOverlapping();`

- [ ] **Step 1: Write failing tests** (`Http::fake()` for LINE):
  - `returns null when everything is normal`.
  - `formats new and ongoing findings, critical first, max 10 bullets`: seed 12 findings → the text contains `• 另有 2 項`; it matches the header line exactly for a fixture of 18 servers with 2 abnormal and 4 ACLs with 1 abnormal.
  - `never includes metric samples`: a check whose metrics contain `jwtSecret` / a journal message → the text doesn't contain it.
  - `pushes to the group id when set, else personal`: assert the `Http::assertSent` body has `to` = `Cxxx` / the user id.
  - `does not send after noon`: travel to 12:05 with an abnormal check → nothing sent, no HealthDigest SyncRun.
  - `sends at most once per day`: run the command twice at 08:10 → one push.
  - `failed check goes to personal only`.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement**.
- [ ] **Step 4: Run** the full suite (the Notifier signature changed). Expected: PASS.
- [ ] **Step 5: Commit** `git commit -m "Health check: LINE group digest"`

---

### Task 10: Admin page 每日巡檢

**Files:**
- Create: `app/Filament/Pages/HealthChecks.php`, `resources/views/filament/pages/health-checks.blade.php`
- Create: `app/Domain/Infra/Health/HealthCheckReport.php` (read model)
- Test: `tests/Feature/Filament/HealthChecksPageTest.php`

**Interfaces:**
- Page: group `NavigationGroup::Ops`, label `每日巡檢`, slug `health-checks`, sort right after `ServerDisks`, icon `Heroicon::OutlinedShieldCheck`. Query param `date` (Y-m-d, default today in Taipei) with ◀ ▶ links. Follow `ServerDisks.php` for the layout and widget style.
- Header: the last HealthCheck SyncRun time and duration, plus an action `立即巡檢` that dispatches `infolink:health-check --force` to the queue (`Artisan::queue`) and shows a notification `已排入巡檢，約 1–2 分鐘後重新整理`.
- `HealthCheckReport::forDate(CarbonImmutable $date): array{servers: list<array>, wafs: list<array>, summary: array{servers:int, abnormal:int, unreachable:int, wafs:int, waf_abnormal:int}}`. Each server row has: label, instance id, account, status, the count columns (journal, oom, ssh_fail, nginx_5xx, docker dies, failed units count), the 7-day mean for each, findings, and the redacted samples. Each WAF row has: name, scope, allowed, blocked, 7-day blocked series (date → blocked), rules, top, findings.
- Body: summary cards; a server table where a cell turns amber/red when a finding with that key is warning/critical and clicking a row expands its findings and samples; a WAF table with a sparkline and an expandable rules/top section; a blind-spots line listing `config('infolink.health.blind_spots')` plus the note `容器內的 nginx（如 scm-app1）不在 5xx 統計內`. Empty state when there is no data: `{date} 沒有巡檢資料`.

- [ ] **Step 1: Write failing tests**:
  - `renders servers, findings and wafs for the date`: the page shows the server label, the finding title, the ACL name and the blind spot `特斯拉LOG`.
  - `shows empty state for a date without data`.
  - `立即巡檢 queues the command`: `Queue::fake()`, call the action, assert queued.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement** the read model, page and view. Use the `tailwindcss-development` skill for the view.
- [ ] **Step 4: Run** the full suite. Expected: PASS. Then open `http://127.0.0.1:8080/admin/health-checks` in the browser and check it at desktop width and at 390 px.
- [ ] **Step 5: Commit** `git commit -m "Health check: admin page"`

---

### Task 11: Live verification, docs, LINE group id

**Files:**
- Modify: `docs/06-servers.md` (new section "每日巡檢": data sources, schedule, thresholds, files, the LINE quota note, how to get the group ID)
- Modify: `.env` (`LINE_GROUP_ID`; local only, not committed)

- [ ] **Step 1: Script on real hosts (read-only).** Run `HealthOutputParser::SCRIPT_PATH` via tinker → `SsmGateway::runScript` against scm `i-0ee34c11107b06f27` (Ubuntu 24.04, docker), one Amazon Linux node (`i-099efd8f487e4e847`) and InvoiceServer `i-055de6f289210043a` (t3.micro). Expected: all `Success`, each run < 60 s, output < 24,000 chars, `HealthOutputParser::parse` succeeds, and the docker list on scm includes `scm-app1` and `mysql8`. Fix the script and repeat until this holds.
- [ ] **Step 2: Full run.** `docker compose restart queue scheduler`, then `docker compose exec -T app php artisan infolink:health-check --force`. Expected: SyncRun Ok, 18 servers checked (stopped clones `Stopped`), 4 WAF rows for yesterday, `tcsb-www` with `top` filled. Note: the known `220.134.215.127` login on react_demo will appear as a critical Insight if it is still inside the 24 h window. That is expected. Report it to Kenneth; don't allowlist it.
- [ ] **Step 3: Get the 影子 group ID** (needs Kenneth's hands for the LINE side). This is temporary and never committed:
  1. Add a throwaway route that logs `source.groupId` from the POST body.
  2. Run `cloudflared tunnel --url http://127.0.0.1:8080`.
  3. Ask Kenneth to set that URL as the webhook in LINE Developers, enable "Allow bot to join group chats", and add or mention the bot in 影子.
  4. Read the ID from the log, then remove the route, stop the tunnel, and ask Kenneth to clear the webhook URL.
  5. Put the ID in `.env` as `LINE_GROUP_ID` and restart queue and scheduler.
- [ ] **Step 4: Digest dry run.** `php artisan infolink:health-digest --force`. Expected: if there are findings, one message lands in 影子; otherwise the SyncRun has stats `sent: 0`. Show Kenneth the text.
- [ ] **Step 5: Docs and commit.** Write the `docs/06-servers.md` section, then `git commit -m "Health check: docs"`.
