# 每日巡檢：SSM 機器 log 與 WAF 異常

> 2026-11-17 · 狀態：設計待確認（已納入 builder check 與 Kenneth 的回覆）

## 1. 目的

Kenneth 想要一個精簡版的 Datadog，但不付 SaaS 費用：**每天自動巡一次所有 SSM 管得到的機器和所有 WAF，有異常就在早上用 LINE 通知「影子」群組，細節則到後台頁面查看。**

現在只有硬碟用量有監控（`infolink:collect-server-disks`，每小時一次）。系統錯誤、OOM、SSH 暴力嘗試、容器反覆重啟、WAF 被打等狀況，都要有人登進去看才會知道。

## 2. 目標、非目標、反目標

**目標**
- 每天清晨對每台 SSM 受管機器跑一次**唯讀**巡檢腳本，收集過去 24 小時的異常訊號。
- 每天收集每個 WAF Web ACL 過去 24 小時的流量與封鎖數；有 WAF logging 的 ACL，另外整理出攻擊來源明細。
- 以每台機器、每個 ACL **自己近 7 天的數字**當基準來判斷異常，再加上幾條「一出現就算異常」的硬規則。
- 每天 08:00 在 LINE「影子」群組發一則摘要，後台另有「每日巡檢」頁面可以看明細和歷史。

**非目標（v1 不做）**
- 即時告警與分鐘級監控，也不安裝 CloudWatch Agent 或任何常駐程式。
- 自動修復，或任何會改變機器狀態的指令。
- 幫其他 3 個 WAF 開 logging。這屬於正式環境的設定變更，需要另外取得 Kenneth 同意。
- 涵蓋不在 SSM 的機器：特斯拉LOG、QRCode引導站、tesla-oauth-asg、asg-tesla-api、VPN。頁面上要列出這些盲點，但不收資料。
- Windows：目前 18 台都是 Linux（Ubuntu 與 Amazon Linux）。遇到 Windows 機器時標成「不支援」並跳過。

**反目標（就算功能能跑，出現這些也算失敗）**
- **天天喊狼來了**：摘要每天都報同一件已知的事，大家就不會再看。所以要用相對基準判斷異常，持續中的問題標成「持續 N 天」，不當成新事件。
- **把機密洩漏到 LINE 群組**：有些 app 開機時會把 JWT secret 印進 log（見 aws-accounts-map 記憶）。**LINE 摘要只放數字和分類，不放原始 log 內容。** 原始樣本只出現在後台，而且存進資料庫前要先遮蔽機密（見 §5.3）。
- 巡檢本身對正式機器造成負擔或風險：腳本必須唯讀，限時 60 秒，以低優先權執行（`nice`、`ionice`）。

## 3. 限制

- **SSM 的內嵌輸出上限約 24,000 字元**，超過的部分會被截斷，而我們沒有設定 S3 輸出。所以腳本輸出必須是精簡的 JSON：每類只回傳數量和最多 5 筆樣本，每筆樣本最多 200 字元。
- 機器上不保證有 `jq` 或 `python`，JSON 要用 bash 或 awk 組出來。Amazon Linux 2 與 2023 都有 journald。
- 帳號由 `.env` 的 `SSM_TARGETS=TCSB@ap-northeast-1,EC@ap-northeast-1` 決定，`~/.aws` 以唯讀方式掛進容器。WAF 使用同一組 profile。CloudFront 範圍的 ACL 和它的指標、log 都在 us-east-1，Regional ACL 則在 ap-northeast-1。
- 目前的 WAF：EC 帳號有 `tcsb-www`（CloudFront，**有 logging**，log group `aws-waf-logs-tcsb-www` 在 us-east-1，約 1.4 GB/天，保留 30 天）、`tesla-prod-external`、`tesla-uat-external`（Regional）；TCSB 帳號有 `scm-waf`（CloudFront）。INFOLINK 帳號沒有 WAF。ACL 每次執行時自動列出，不要寫死。
- LINE 推播目前只送給一個人（`services.line.user_id`）。要推到群組需要 group ID（`C` 開頭），見 §7。
- queue 和 scheduler 容器會把程式碼留在記憶體裡，改完程式要 `docker compose restart queue scheduler`。

## 4. 做法比較（已選 A）

| | 做法 | 取捨 |
| --- | --- | --- |
| **A ✅** | 每天透過 SSM Run Command 跑唯讀巡檢腳本，WAF 用 CloudWatch 指標，`tcsb-www` 另外跑 Logs Insights | 幾乎零成本，不用在機器上裝任何東西，沿用現有的 `SsmGateway` 和硬碟收集器模式。缺點是每天只看一次，沒有全文搜尋 |
| B | 每台機器裝 CloudWatch Agent，把 log 送上 CloudWatch Logs | 最接近 Datadog，可以即時查。但要改每台正式機器，log 傳輸按量計費（約 US$0.76/GB），對每天一次的需求太重 |
| C | Datadog 或 Grafana Cloud | 功能最完整，但每台主機每月 US$15–23，資料也不在自己的後台，跟注意事項和 LINE 流程整合不起來 |

Kenneth 選了 A。

## 5. 設計

### 5.1 流程與排程

```
06:30  infolink:health-check
         ├─ ServerHealthCollector：每個 SSM target → 列出機器 → 依平台送巡檢腳本 → 解析 JSON → 存 server_health_checks
         ├─ WafCollector：每個 profile × {CLOUDFRONT@us-east-1, REGIONAL@ap-northeast-1} → ListWebACLs
         │     → CloudWatch 取 24h Allowed/Blocked（ACL 總數＋各規則）→ 有 logging 的再跑 Logs Insights → 存 waf_daily_stats
         └─ HealthEvaluator：跟近 7 天基準比較 → 產生 findings（存在每筆紀錄的 findings 欄位）
08:00  infolink:health-digest → 組 LINE 摘要 → 推到影子群組（LINE_GROUP_ID）
```

- **Mac 不一定整晚開著**（實測近兩週有 2 天早上沒跑硬碟收集）：scheduler 不會補跑，所以兩個指令都改成**每 10 分鐘檢查一次、一天只做一次**。巡檢在 06:30 之後、今天還沒有成功巡檢時執行；摘要在 08:00 之後、今天的巡檢已完成且還沒發過摘要時發送。超過 12:00 還沒有今天的巡檢就不再推群組，只在頁面上標示「今日未巡檢」，以免開機時一口氣洗版。（我的判斷）
- 兩個指令分開，摘要才能在勿擾時段結束（08:00）後送出，收集若失敗也能單獨重跑。
- 兩者都寫入 `sync_runs`，新增 `SyncJob::HealthCheck`（標籤「每日巡檢」），所以現有的「資料過期／同步失敗」規則也會涵蓋巡檢。
- 後台頁面有「立即巡檢」按鈕，可以手動觸發（丟進 queue）。
- 統計窗口是**執行當下往前 24 小時**。WAF 用前一個完整的台灣日（00:00–24:00），這樣跟基準比較時口徑一致。

### 5.2 機器巡檢腳本（Linux）

原始檔放在 `scripts/health/linux-health.sh`，執行時以 `AWS-RunShellScript` 的 commands 內容送出。全部唯讀，任何一項失敗都輸出 `null`，不讓整支腳本中斷。最後輸出一行 JSON：

| key | 內容 | 取得方式（建議） |
| --- | --- | --- |
| `journal_err` | 24h 內 priority ≤ err 的訊息數，加上依訊息分組後最多的 5 組（取前 200 字元，並去掉數字和 PID 以便歸類） | `journalctl --since -24h -p err -q -o cat` |
| `oom` | OOM kill 次數與被殺的程序名稱 | `journalctl -k --since -24h` 中 `Out of memory\|oom-kill\|Killed process` |
| `kernel_err` | I/O error、EXT4/XFS error、segfault、hung task 的次數與樣本 | 同上，kernel log |
| `ssh_fail` | 失敗登入次數，以及前 5 個來源 IP 與各自次數 | journal 中 `sshd` 的 `Failed password\|Invalid user\|authentication failure` |
| `ssh_login` | **成功**登入的來源 IP 與帳號（去重） | `Accepted (publickey\|password) for X from IP` |
| `docker` | 每個容器的名稱、狀態、24h 內 `die` 事件數、`restarting`、`unhealthy` | `docker ps -a`、`docker events --since 24h --until 0s --filter event=die`；沒有 docker 時為 `null` |
| `nginx_5xx` | 主機 nginx access log 24h 內的 5xx 數量與最多的 5 個 URI | `/var/log/nginx/access*.log`（含 `.1`），依時間戳過濾 24h。容器內的 nginx（scm-app1）v1 不涵蓋，頁面上要註明 |
| `failed_units` | `systemctl --failed` 的單元名稱 | |
| `reboot_required` | 是否存在 `/var/run/reboot-required`（Amazon Linux 用 `needs-restarting -r`，沒有這個指令時為 `null`） | |
| `snapshot` | uptime 天數、load 1/5/15、記憶體與 swap 使用率 | `/proc` |

- **讀取輸出要用 `GetCommandInvocation`**（逐台，上限約 24,000 字元）。現有 `SsmGateway` 用的 `ListCommandInvocations --details` 只回傳前約 2,500 字元，不夠用。
- SendCommand 參數：`TimeoutSeconds 120`、`executionTimeout 60`，Comment 為 `infolink: daily health check (read-only)`，整支腳本以 `nice -n 19 ionice -c3` 執行。
- 各類的實際指令、正規表示式和 JSON 組法留給實作者決定。但要在一台 Ubuntu 24.04（例如 scm）和一台 Amazon Linux 上實際跑過，確認輸出不超過 24,000 字元。

### 5.3 遮蔽機密

樣本存進資料庫前先做遮蔽：`(secret|password|passwd|token|key|authorization|jwt)\s*[:=]\s*\S+` 換成 `***`，長度 ≥ 32 的 base64 或 hex 字串換成 `***`。遮蔽在 PHP 端進行，因為腳本端遮蔽規則難以測試。另外，LINE 摘要本來就不帶樣本。

### 5.4 WAF 收集

- **所有 ACL**：CloudWatch `AWS/WAFV2` 的 `AllowedRequests` 和 `BlockedRequests`（也收 `CountedRequests`），維度 `WebACL`、`Rule`（Regional 另有 `Region`）。取前一日總和，ACL 總數和各規則分開存。
- **有 logging 的 ACL**（執行時用 `GetLoggingConfiguration` 判斷，目前只有 `tcsb-www`）：對前一日跑 Logs Insights，取得：
  - 被封鎖請求的前 10 個 client IP（附國家）、前 10 個國家、前 10 個 URI，以及前 5 個終止規則（`terminatingRuleId`）。
  - 每天約掃 1.4 GB，費用約 US$0.01。查詢以非同步方式送出，最多等待 60 秒。

### 5.5 異常判斷（HealthEvaluator）

每筆紀錄產生一組 findings：`{key, level: notice|warning|critical, title, value, baseline, streak_days}`。

**相對基準**（適用於數量型指標：`journal_err`、`kernel_err`、`ssh_fail`、`nginx_5xx`、docker `die` 總數、WAF blocked/allowed）
- 基準是同一台機器（或同一個 ACL）近 7 次成功巡檢的平均值；少於 3 次時不比較，只套用硬規則。
- 異常的條件是 `今日 ≥ max(倍數 × 基準, 下限)`。預設倍數 3；下限分別是 journal 50、kernel 1、ssh_fail 200、5xx 100、die 3、WAF blocked 1,000。等級為 warning；達到 10 倍且超過下限時升為 critical。
- WAF allowed 也要比較：比基準高 3 倍（可能是攻擊沒被擋下）算 warning；低於基準的 30%（可能網站掛了或 DNS 出問題）也算 warning。
- 倍數、下限、白名單都放在 `config/infolink.php` 的 `health` 區塊，**v1 不做成後台可編輯**（我的判斷：先跑兩週再調整）。

**硬規則**（不看基準）
| 情況 | 等級 |
| --- | --- |
| 機器 SSM 離線，或巡檢失敗、逾時 | warning（見下方「停機的機器」） |
| OOM kill ≥ 1 | warning；同一天 ≥ 3 次為 critical |
| kernel I/O 或檔案系統錯誤 ≥ 1 | critical |
| 成功登入的來源 IP 不在白名單（`211.72.1.43`、`10.0.0.0/8`、`172.16.0.0/12`、`192.168.0.0/16`，可在 config 設定） | critical |
| 容器狀態為 `restarting` 或 `unhealthy`，或 24h 內 die ≥ 3 次 | warning |
| 有 failed systemd unit | warning |
| reboot required 持續 ≥ 14 天 | notice |
| 記憶體加 swap 使用率 ≥ 90% | warning |

- **停機的機器**：先用 EC2 `DescribeInstances` 看狀態。上次巡檢時已經是 stopped 的機器（例如刻意留著的 clone）只在頁面上顯示為「已停機」，不計入摘要和機器總數；上次還在跑、這次變成 stopped 或 SSM 離線的，算 warning。（我的判斷）
- **持續天數**：同一台機器的同一個 finding key 若昨天也出現，`streak_days` 加 1。摘要顯示「持續 N 天」並排在新事件後面。
- **critical 會建立 Insight**（fingerprint `health:<instance或acl>:<key>`），走現有的 Notifier 流程，因此立即推 LINE 給個人，並出現在小鈴鐺。某一天這個 finding 不再出現，Insight 就自動結案。warning 和 notice 只出現在摘要和頁面上，不建立 Insight，以免洗版。
  - 實作上可以用一個新的 AlertRule（`server-health`），讓它讀取最新一次的巡檢結果，模式跟 `ServerDiskRule` 一樣。是否這樣做留給實作者決定。

### 5.6 LINE 摘要（08:00，影子群組）

**只在有 warning 或 critical 時才推「影子」群組；全部正常的日子不推**（頁面照常更新）。原因是 LINE 免費方案每月 200 則，推群組時每個成員各算一則（2026-11 已用 36 則），每天都推會用光額度，連個人的 critical 通知都會被拒絕。

有異常時：

```
⚠️ 每日巡檢 11/17：18 台機器（2 台異常）、4 個 WAF（1 個異常）

🔴 新
• 電商 Scheduler｜OOM kill 4 次（php）
• scm｜非白名單 IP 登入 ubuntu ← 1.2.3.4
🟡 新
• tcsb-www｜封鎖 38,201 次（平時 4,100，9.3×），最多：CN、/wp-login.php
⏳ 持續
• Tesla PROD API｜pm2 相關 failed unit（持續 3 天）

明細：http://127.0.0.1:8080/admin/health-checks
```

- 只放數字和分類，**不放原始 log**。最多列 10 項，其餘顯示「另有 N 項」。
- notice 等級不進摘要，只顯示在頁面。
- 如果巡檢本身失敗（`sync_run` 是 failed），只推給**個人**（`LINE_USER_ID`）「❌ 今日巡檢失敗：<錯誤>」，不推群組。12:00 前沒有今天的資料時，什麼都不推，只在頁面標示「今日未巡檢」。

### 5.7 後台頁面「每日巡檢」

放在「維運」群組，與「硬碟空間」並列，網址 `/admin/health-checks`。

```
[日期選擇 ◀ 11/17 ▶]  上次巡檢 06:30（7 秒） [立即巡檢]
┌ 卡片：機器 18｜異常 2｜無法巡檢 0｜WAF 4｜WAF 異常 1 ┐
機器
| 機器 | 帳號 | 狀態 | 錯誤 log | OOM | SSH 失敗 | 5xx | 容器 | 其他 |
  每格顯示今日數值，並以小字顯示 7 日平均；異常的格子標黃或紅。點一列展開，看 findings 與已遮蔽的樣本。
WAF
| ACL | 範圍 | 允許 | 封鎖 | 7 日封鎖迷你圖 | 狀態 |
  點一列展開，看各規則的封鎖數；tcsb-www 另外顯示前幾名 IP、國家、URI、規則。
盲點：特斯拉LOG、QRCode引導站、tesla-oauth-asg、asg-tesla-api、VPN 不在 SSM，未巡檢。
```

## 6. 資料表

| 表 | 主要欄位 |
| --- | --- |
| `server_health_checks` | `server_id`（FK servers）、`checked_at`、`status`（ok/warning/critical/unreachable/unsupported）、`metrics` json（腳本解析並遮蔽後的結果）、`findings` json、`error`。index (`server_id`, `checked_at`) |
| `waf_daily_stats` | `account`、`scope`、`region`、`web_acl`、`date`、`allowed`、`blocked`、`counted`、`rules` json（各規則的 allowed/blocked）、`top` json（IP、國家、URI、規則，沒有 logging 時為 null）、`findings` json、`status`。unique (`account`, `web_acl`, `date`) |

- 機器沿用現有的 `servers` 表，巡檢時同樣會 upsert，邏輯可以從 `ServerDiskCollector` 抽出來共用。
- 保留 90 天，每次執行後清掉更舊的資料。
- 重跑同一天是冪等的：WAF 依 unique key 更新；機器巡檢則每次新增一筆，頁面和摘要取當天最新的那筆。

## 7. LINE 群組

- 新增 `services.line.group_id`（`LINE_GROUP_ID`）。`LineMessenger::push()` 增加選填的 `$to` 參數。只有巡檢摘要送到群組，其他通知維持送給個人。沒有設定 `LINE_GROUP_ID` 時，摘要改送個人，並寫一筆 warning log。
- **取得群組 ID**：app 只在本機，沒有對外 webhook。做法是在 LINE Developers 後台確認 bot 可以加入群組，然後開一個臨時通道（cloudflared quick tunnel），把 webhook 指向一個暫時的路由，只記錄 `source.groupId`。把 bot 加進「影子」群組（或在群組裡發一句話）就能拿到 ID，然後關掉通道、移除 webhook。這個暫時路由不 commit。
- 推到群組一樣算在 LINE 免費方案的每月訊息數內：每則推播乘以群組人數。每天 1 則摘要加上偶爾的 critical，量很小，但實作者要在文件中註明。

## 8. 程式位置（建議）

| 檔案 | 用途 |
| --- | --- |
| `scripts/health/linux-health.sh` | 巡檢腳本 |
| `app/Domain/Infra/SsmGateway.php` | 加上通用的 `runCommand()`，讓硬碟和巡檢共用 |
| `app/Domain/Infra/Health/ServerHealthCollector.php`、`HealthOutputParser.php`、`Redactor.php` | 機器巡檢 |
| `app/Domain/Infra/Health/WafGateway.php`、`WafCollector.php` | WAF（AWS SDK：WAFV2、CloudWatch、CloudWatchLogs） |
| `app/Domain/Infra/Health/HealthEvaluator.php` | 基準比較、硬規則、持續天數 |
| `app/Domain/Infra/Health/HealthDigest.php` | 組 LINE 文字 |
| `app/Console/Commands/RunHealthCheck.php`、`SendHealthDigest.php` | 兩個排程指令 |
| `app/Filament/Pages/HealthChecks.php` | 頁面 |
| `docs/06-servers.md` | 補上「每日巡檢」章節 |

## 9. 測試

- Parser、Redactor、Evaluator、Digest 都是純邏輯，用假資料寫單元測試，例如基準不足、剛好等於下限、持續天數、白名單 CIDR、遮蔽樣本。
- Collector 用 fake gateway 測試，不要在測試裡呼叫 AWS。
- 測試資料庫安全請依照 docker-test-db-safety 記憶的指令執行，不要動到正式資料庫。
- 上線前在 scm（Ubuntu 24.04）、Amazon Linux 各一台和 InvoiceServer（t3.micro，資源小）上實際跑過腳本，確認耗時 < 60 秒、輸出 < 24,000 字元。

## 10. 留給實作者決定

各項 grep 的正規表示式、JSON 組法、Filament 元件的選用、資料表欄位的細節、log 訊息分組的演算法、cloudflared 的實際操作步驟。

## 11. 我替 Kenneth 做的判斷（請確認）

1. 06:30 巡檢、08:00 發摘要。
2. ~~全部正常也發一行摘要~~ → Kenneth 2026-11-17 決定：只在有異常時推群組，以免用光 LINE 免費額度。
3. 只有 critical 會建立 Insight，並立即推 LINE 給個人；warning 只出現在早上的摘要。
4. 判斷異常的門檻寫在 config，不做後台編輯畫面。
5. 非白名單 IP 成功登入算 critical。白名單：`211.72.1.43` 加上內網位址（Kenneth 2026-11-17 確認）。註：react_demo `i-0f901edbcfbb2c93b` 近 14 天有 2 次從 `220.134.215.127` 登入，來源尚未確認；若是正常使用，上線後第一次巡檢就會報成 critical。
6. 資料保留 90 天。
