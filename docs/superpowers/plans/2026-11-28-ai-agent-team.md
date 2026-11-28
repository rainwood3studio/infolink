# AI 經營團隊（V2 標準版）Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** 把現有「一個 AI 顧問」拆成有名字、分工的 AI 主管團隊：各主管每週交分報告，CEO 彙整週報，董事長每月審閱，全部顯示在 infolink 新的「AI 經營團隊」頁。

**Architecture:** 沿用現有管線（MCP prompt → `scripts/claude-analysis.sh` → `claude -p` → `save_report` 寫回 app → Filament 頁顯示）。新增 `AgentRole` enum 當「作者」，`reports`／`insights`／`action_items` 加 `agent` 欄位；新增兩種報告類型（`agent_brief` 每週每主管一份、`board_monthly`）；新增兩個 prompt、改一個（`weekly-company-review` 成為 CEO 啟航）；新增兩個 Filament 頁。排程預設不安裝，要 Kenneth 明確 opt-in。

**Tech Stack:** Laravel 12、Filament 4、laravel/mcp、Pest、PostgreSQL、launchd + bash。

**Spec:** 本對話中確認的規劃（V2 標準版、權限先 L0 兩週再 L1）與 prototype https://claude.ai/artifact/NAhaPFSC9wvZomEod1LREr（畫面 ①②③；④手機推播沿用現有 weekly_company 推播，不在本計畫內）。

## Global Constraints

- V2 成員固定 6 位（enum 值 → 名字 · 職稱 · 頭像字 · 顏色）：`chairman` 鎮遠 · 董事長 · 鎮 · `#334155`；`ceo` 啟航 · CEO 執行長 · 啟 · `#1e3a8a`；`cfo` 金算 · CFO 財務長 · 金 · `#047857`；`coo` 如期 · COO 營運長 · 如 · `#b45309`；`cto` 鐵衛 · CTO 技術長 · 鐵 · `#0f766e`；`cso` 拓客 · CSO 業務長 · 拓 · `#be185d`。
- 寫分報告的主管只有 `cfo`、`coo`、`cto`、`cso`；`ceo` 寫 `weekly_company`；`chairman` 寫 `board_monthly`。
- 權限等級 `config('infolink.agents.permission')`，env `AGENT_TEAM_PERMISSION`，值 `L0`|`L1`，**預設 `L0`**。L0：只能 `save_report`；L1：另可 `raise_insight`／`create_action_item`（帶 `agent`）。L2／L3 不在本計畫。
- 燈號沿用 `CompanyAdvisor::STATUSES`（`red`／`yellow`／`green`），頁面文字：紅＝需處理、黃＝注意、綠＝正常、沒有報告＝尚未報告。
- 新 launchd 排程**不加進** `install-launchd.sh` 預設 LABELS；只有 `--with-agent-team` 才安裝（見記憶：新排程上線前要 Kenneth 同意）。
- 所有 UI 文字繁體中文；金額整數新台幣；Markdown body 照現有頁面的方式安全渲染（不可輸出未跳脫 HTML）。
- 測試在 Postgres 跑：`docker compose exec -T app sh -c 'DB_CONNECTION=pgsql DB_DATABASE=infolink_test php vendor/bin/pest <path>'`。不要在 host 跑 `migrate:fresh`。

## Review Focus

1. **團隊排程沒裝、或某位主管當週沒交分報告**：CEO 週報要照舊自己看各面向（現行行為），團隊頁那張卡要顯示「尚未報告」，不能壞掉 → Task 4、Task 6 各有測試。
2. **重跑同一週的分報告**：要覆蓋同一份（每主管一份），不能讓 cfo 和 coo 互相覆蓋 → Task 2 測試。
3. **舊資料 `agent` 是 null**（既有報告、注意事項、待辦）：頁面與工具輸出都不能噴錯，動態牆只列 `agent` 不為 null 的 → Task 1、Task 6 測試。
4. **metrics_snapshot 形狀不對**（Claude 漏欄位、燈號值不在清單內）：頁面降級成「沒有評估」並照樣顯示 body，不可 500 → Task 6 測試。
5. **`agent_brief` 沒帶 `agent`、或 `agent` 值不在 enum 內**：`save_report` 回驗證錯誤並說明可用值 → Task 2 測試。

---

### Task 1: `AgentRole` enum 與 `agent` 欄位

**Files:**
- Create: `app/Enums/AgentRole.php`
- Create: `database/migrations/2026_11_28_100000_add_agent_to_reports_insights_action_items.php`
- Modify: `app/Models/Report.php`、`app/Models/Insight.php`、`app/Models/ActionItem.php`（fillable 加 `agent`，cast `AgentRole::class`）
- Test: `tests/Unit/Enums/AgentRoleTest.php`、`tests/Feature/Models/AgentColumnTest.php`

**Interfaces:**
- Produces: `enum AgentRole: string implements HasLabel, HasColor`，cases `Chairman='chairman'`、`Ceo='ceo'`、`Cfo='cfo'`、`Coo='coo'`、`Cto='cto'`、`Cso='cso'`。方法：`personName(): string`（金算）、`title(): string`（CFO 財務長）、`getLabel(): string`（`金算 · CFO 財務長`）、`initial(): string`、`hex(): string`、`getColor(): string`（Filament 色名，任選）、`personality(): string`、`charter(): string`（負責範圍一句話）、`tools(): array<int,string>`（MCP 工具名）、`static briefWriters(): array<int,self>`（`[Cfo, Coo, Cto, Cso]`，此順序即頁面順序）。
- 欄位：三張表各加 `string('agent', 16)->nullable()->index()`。

`personality()`／`charter()`／`tools()` 的值：
- cfo：保守、對數字有潔癖 ／ 現金水位、應收催款、現金流推估、固定支出 ／ `get_cash_position, list_receivables, analyze_cash_flow, revenue_outlook, expense_calendar`
- coo：盯進度、盯瓶頸 ／ 結案、驗收隊列（文豪一人驗收）、可請款項目、人力投入 ／ `closing_projects, acceptance_queue, redmine_summary, billing_progress, project_pnl`
- cto：謹慎、先看風險 ／ 主機健康、備份、同步與資料新鮮度、開發活動 ／ `dev_activity_summary, list_insights, tracked_issues`
- cso：樂觀但量化 ／ 商機漏斗、客戶關係、報價追蹤、收入缺口 ／ `list_deals, customer_overview, revenue_outlook`
- ceo：果斷、抓重點 ／ 彙整分報告、排下週前三要事 ／ `list_reports, get_report`
- chairman：看長期、問為什麼 ／ 每月檢視方向、挑戰 CEO ／ `list_reports, get_report, query_metrics`

- [ ] **Step 1: 寫失敗測試**

```php
// tests/Unit/Enums/AgentRoleTest.php
it('names the six V2 agents', function () {
    expect(array_map(fn ($a) => $a->getLabel(), AgentRole::cases()))->toBe([
        '鎮遠 · 董事長', '啟航 · CEO 執行長', '金算 · CFO 財務長',
        '如期 · COO 營運長', '鐵衛 · CTO 技術長', '拓客 · CSO 業務長',
    ]);
    expect(AgentRole::briefWriters())->toBe([AgentRole::Cfo, AgentRole::Coo, AgentRole::Cto, AgentRole::Cso]);
    expect(AgentRole::Cfo->initial())->toBe('金');
    expect(AgentRole::Cfo->tools())->toContain('list_receivables');
});

// tests/Feature/Models/AgentColumnTest.php
it('stores and casts the agent on reports, insights and action items', function () {
    $report = Report::factory()->create(['agent' => AgentRole::Cfo]);
    expect($report->fresh()->agent)->toBe(AgentRole::Cfo);
    expect(Insight::factory()->create(['agent' => 'coo'])->fresh()->agent)->toBe(AgentRole::Coo);
    expect(ActionItem::factory()->create()->fresh()->agent)->toBeNull();
});
```

- [ ] **Step 2: 跑測試確認失敗**（`... php vendor/bin/pest tests/Unit/Enums/AgentRoleTest.php tests/Feature/Models/AgentColumnTest.php`，預期 class AgentRole not found）
- [ ] **Step 3: 實作 enum、migration、三個 model 的 fillable／cast**
- [ ] **Step 4: 跑測試確認通過**
- [ ] **Step 5: Commit** `git commit -m "AI team: AgentRole enum and agent column on reports, insights, action items"`

---

### Task 2: 報告類型與寫入工具帶 `agent`

**Files:**
- Modify: `app/Enums/ReportType.php`（加 `AgentBrief='agent_brief'` 標籤「主管分報告」、`BoardMonthly='board_monthly'` 標籤「董事會月報」）
- Modify: `app/Domain/Reports/ReportService.php`
- Modify: `app/Mcp/Tools/SaveReport.php`、`RaiseInsight.php`、`CreateActionItem.php`、`GetReport.php`、`ListReports.php`
- Modify: `app/Domain/Insights/InsightService.php`（若 raise 不透傳屬性才需改）
- Test: `tests/Feature/Mcp/Write/SaveReportTest.php`、`InsightToolsTest.php`、`ActionItemToolsTest.php`（加案例）

**Interfaces:**
- Consumes: `AgentRole`（Task 1）
- Produces:
  - `ReportService::periodKey(ReportType $type, CarbonInterface $periodStart, ?AgentRole $agent = null): string` → `agent_brief` 時為 `agent_brief:cfo:2026-11-23`，其他類型不變（`weekly_company:2026-11-23`）。
  - `ReportService::save()` 的 `$attributes` 多接受 `agent`（`AgentRole|string|null`）；`AgentBrief` 沒有 agent 時丟 `InvalidArgumentException`。
  - `normalisePeriodStart`：`AgentBrief` → 週一；`BoardMonthly` → 1 日。`defaultPeriodEnd` 同 weekly／monthly。
  - 工具參數：`save_report`、`raise_insight`、`create_action_item` 多一個選填 `agent`（enum 值）；`save_report` 在 `type=agent_brief` 時 `agent` 必填。`get_report`／`list_reports` 輸出 `agent`；`list_reports` 可用 `agent` 篩選。

- [ ] **Step 1: 寫失敗測試**

```php
it('keeps one agent brief per agent per week', function () {
    $tool = fn (string $agent, string $body) => InfolinkServer::actingAs(mcpUser(['read', 'write']))
        ->tool(SaveReport::class, ['type' => 'agent_brief', 'agent' => $agent, 'period_start' => '2026-11-26', 'title' => 't', 'body' => $body]);
    $tool('cfo', 'v1')->assertOk();
    $tool('coo', 'coo')->assertOk();
    $tool('cfo', 'v2')->assertOk();

    expect(Report::where('type', 'agent_brief')->count())->toBe(2);
    expect(Report::where('agent', 'cfo')->sole())
        ->body->toBe('v2')
        ->period_start->toDateString()->toBe('2026-11-23')
        ->external_key->toBe('agent_brief:cfo:2026-11-23');
});

it('requires a known agent for agent briefs', function (array $args, string $message) {
    InfolinkServer::actingAs(mcpUser(['read', 'write']))
        ->tool(SaveReport::class, ['type' => 'agent_brief', 'period_start' => '2026-11-23', 'title' => 't', 'body' => 'b', ...$args])
        ->assertHasErrors([$message]);
})->with([
    'missing' => [[], 'agent'],
    'unknown' => [['agent' => 'cmo'], 'chairman, ceo, cfo, coo, cto, cso'],
]);

it('records the agent on insights and action items', function () {
    // raise_insight 帶 agent: 'cfo' → Insight::sole()->agent === AgentRole::Cfo；不帶 → null
    // create_action_item 帶 agent: 'coo' → ActionItem::sole()->agent === AgentRole::Coo
});
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 實作 ReportType、ReportService、五個工具**（`agent` 驗證用 `Rule::in(self::enumValues(AgentRole::class))`，錯誤訊息列出全部值，格式比照 `type.in`）
- [ ] **Step 4: 跑 `tests/Feature/Mcp` 全部確認通過**（既有 SaveReport 測試不能壞）
- [ ] **Step 5: Commit** `git commit -m "AI team: agent_brief and board_monthly reports; write tools record the agent"`

---

### Task 3: 權限設定與主管分報告 prompt（`agent-brief`）

**Files:**
- Modify: `config/infolink.php`（加 `'agents' => ['permission' => env('AGENT_TEAM_PERMISSION', 'L0')]`）、`.env.example`（加 `AGENT_TEAM_PERMISSION=L0`）
- Create: `app/Mcp/Prompts/AgentWeeklyBrief.php`
- Test: `tests/Feature/Mcp/Prompts/AgentWeeklyBriefTest.php`

**Interfaces:**
- Consumes: `AgentRole`（Task 1）、`InfolinkPrompt` 的 `parseDate()`／`domainCaveats()`（既有）
- Produces: prompt 名稱 `agent-brief`，引數 `agent`（必填，`AgentRole::briefWriters()` 的值）與 `week`（選填 YYYY-MM-DD，預設今天，正規化成週一）。要求 Claude 用 `save_report` 寫 `type: agent_brief`、`agent: <值>`、`period_start: <週一>`、`notify: false`，`metrics_snapshot` 的形狀如下（Task 4、6 都靠它）：

```json
{"brief": {"status": "red|yellow|green", "headline": "30 字內",
           "findings": ["現況 3–5 點，附數字"], "recommendations": ["建議"],
           "decisions": [{"title": "需要 Kenneth 決定的事", "why": "理由與數字", "recommend": "推薦選項"}]}}
```

prompt 內容（繁中）：開頭「你是聯騰資訊的{title}「{personName}」。個性：{personality}。負責：{charter}。」→ 先 `get_briefing` → 必須實際呼叫 `tools()` 列的每個工具 → `list_reports`（`type: agent_brief`、`agent` 同自己，最近 1 份）跟上週比 → 報告格式（第一行一句話；`## 現況`、`## 要注意`、`## 建議`、`## 需要 Kenneth 決定`；400–900 字）→ 權限段落 → 帶入 `domainCaveats()`。

權限段落：
- L0：「本週權限 L0：**不要** `raise_insight`、`create_action_item`，發現的事寫在報告裡即可。」
- L1：「本週權限 L1：可以 `raise_insight`／`create_action_item`，一律帶 `agent: {值}`；先 `list_insights`／`list_action_items` 避免重複。」

- [ ] **Step 1: 寫失敗測試**

```php
beforeEach(fn () => $this->travelTo('2026-11-29 21:00:00'));

it('briefs each agent in its own voice and tools', function (string $agent, string $name, string $tool) {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => $agent])
        ->assertOk()
        ->assertSee([$name, $tool, 'get_briefing', "agent: {$agent}", 'type: agent_brief', 'period_start: 2026-11-23', '"brief"', '文豪']);
})->with([
    ['cfo', '金算', 'list_receivables'],
    ['coo', '如期', 'acceptance_queue'],
    ['cto', '鐵衛', 'dev_activity_summary'],
    ['cso', '拓客', 'list_deals'],
]);

it('forbids insights and action items at L0 and allows them at L1', function () {
    config(['infolink.agents.permission' => 'L0']);
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee('本週權限 L0')->assertDontSee('本週權限 L1');
    config(['infolink.agents.permission' => 'L1']);
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => 'cfo'])
        ->assertSee(['本週權限 L1', 'agent: cfo']);
});

it('rejects agents that do not write briefs', function (string $agent) {
    InfolinkServer::actingAs(mcpUser())->prompt(AgentWeeklyBrief::class, ['agent' => $agent])->assertHasErrors();
})->with(['ceo', 'chairman', 'cmo']);
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 實作 config 與 `AgentWeeklyBrief`**（照 `CompanyAdvisor` 的結構；prompt 會被 `InfolinkServer` 自動 discover）
- [ ] **Step 4: 跑測試確認通過，並跑 `tests/Feature/Mcp/Prompts` 全部**
- [ ] **Step 5: Commit** `git commit -m "AI team: agent-brief prompt with L0/L1 permission switch"`

---

### Task 4: CEO 啟航：`weekly-company-review` 改成先讀分報告

**Files:**
- Modify: `app/Mcp/Prompts/WeeklyCompanyReview.php`
- Test: `tests/Feature/Mcp/Prompts/AnalysisPromptsTest.php`（加案例；既有 assertSee 全部保留）

**Interfaces:**
- Consumes: `agent_brief` 報告與其 `metrics_snapshot.brief`（Task 3）
- Produces: `weekly_company` 報告帶 `agent: ceo`，`metrics_snapshot` 在既有指標之外多一個 `ceo` 鍵（Task 6 讀它）：

```json
{"ceo": {"headline": "一句話 60 字內",
         "done": [{"text": "…", "agent": "coo"}],
         "plan": [{"text": "…", "agent": "cfo"}],
         "decisions": [{"title": "…", "by": "cfo", "why": "…", "counterpoint": "反面考量", "recommend": "…"}],
         "risks": ["…"]}}
```

改法：description 改成「CEO 啟航每週週報（週一 09:00）…」；開頭加角色句（啟航・CEO・果斷抓重點）；步驟 1 之前插入新步驟「`list_reports`（`type: agent_brief`、`from: {$start}`）讀本週各主管分報告；有分報告就以它們為主、引用時標註主管名字，缺哪位就自己補看該面向；一份都沒有就照下面原本的步驟全部自己看」；`decisions` 合併各分報告的 `decisions`，每項要自己寫一句 `counterpoint`；`save_report` 那行加 `agent: ceo` 與上述 `ceo` 形狀。其他既有內容（推播、vault、caveats）不動。

- [ ] **Step 1: 寫失敗測試**

```php
test('weekly-company-review is written by CEO 啟航 from the agent briefs', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(WeeklyCompanyReview::class)
        ->assertOk()
        ->assertSee(['啟航', 'type: agent_brief', '一份都沒有就照下面原本的步驟', 'agent: ceo', '"ceo"', 'counterpoint']);
});
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 修改 prompt**
- [ ] **Step 4: 跑 `tests/Feature/Mcp/Prompts` 全部確認通過**
- [ ] **Step 5: Commit** `git commit -m "AI team: weekly company review becomes CEO 啟航 and consolidates agent briefs"`

---

### Task 5: 董事長鎮遠：`board-monthly` prompt

**Files:**
- Create: `app/Mcp/Prompts/BoardMonthlyReview.php`
- Test: `tests/Feature/Mcp/Prompts/BoardMonthlyReviewTest.php`

**Interfaces:**
- Produces: prompt 名稱 `board-monthly`，引數 `month`（YYYY-MM，預設上個月）。要 Claude 讀該月所有 `weekly_company` 與 `monthly_finance`（`list_reports` + `get_report`）、上一份 `board_monthly`，用 `query_metrics` 看月度趨勢，寫 `save_report`：`type: board_monthly`、`agent: chairman`、`period_start: <月 1 日>`、`notify: false`，`metrics_snapshot`：

```json
{"board": {"headline": "一句話", "questions": ["給 CEO 的尖銳問題，剛好 3 個"], "goals": ["下個月要達成的事"], "previous_followup": "上個月問題的回應情況"}}
```

報告格式：第一行一句話、`## 本月觀察`、`## 給 CEO 的三個問題`、`## 下個月目標`、`## 上個月追蹤`；500–1,000 字；唯讀（不 raise_insight／create_action_item，不論權限等級）。

- [ ] **Step 1: 寫失敗測試**

```php
beforeEach(fn () => $this->travelTo('2026-12-02 09:30:00'));

it('reviews last month as chairman 鎮遠', function () {
    InfolinkServer::actingAs(mcpUser())->prompt(BoardMonthlyReview::class)
        ->assertOk()
        ->assertSee(['鎮遠', 'type: weekly_company', 'type: monthly_finance', 'type: board_monthly', 'agent: chairman', 'period_start: 2026-11-01', '"questions"', '剛好 3 個'])
        ->assertSee('不要 `raise_insight`');
});
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 實作 prompt**
- [ ] **Step 4: 跑測試確認通過**
- [ ] **Step 5: Commit** `git commit -m "AI team: board-monthly prompt for chairman 鎮遠"`

---

### Task 6: 「AI 經營團隊」頁（prototype ①）

**Files:**
- Create: `app/Domain/Agents/AgentTeam.php`
- Create: `app/Filament/Pages/AgentTeam.php`（slug `agent-team`，nav「AI 經營團隊」，`navigationSort = -2`，icon `Heroicon::OutlinedUserGroup`）
- Create: `resources/views/filament/pages/agent-team/index.blade.php`
- Test: `tests/Feature/Domain/Agents/AgentTeamTest.php`、`tests/Feature/Filament/AgentTeamPageTest.php`

**Interfaces:**
- Consumes: Task 1–5 的報告與 snapshot 形狀
- Produces（`App\Domain\Agents\AgentTeam`）：
  - `card(AgentRole $agent): array{agent: AgentRole, status: ?string, headline: ?string, report: ?Report, cadence: string}`：`cfo/coo/cto/cso` 讀最新 `agent_brief`；`ceo` 讀最新 `weekly_company`（`headline` 取 `ceo.headline`）；`chairman` 讀最新 `board_monthly`（`board.headline`）。`status` 不在 `CompanyAdvisor::STATUSES` 內就是 null。`cadence`：分報告主管「每週日 21:00」、ceo「每週一 09:00」、chairman「每月 2 日」。
  - `roster(): array<string, array<int, array>>`：分組 `董事會`（chairman）、`執行長`（ceo）、`各部門主管`（briefWriters 順序）。
  - `ceoSummary(): ?array{report: Report, headline: string, plan: array, decisions: array}`：最新且帶 `ceo` snapshot 的 `weekly_company`；沒有就 null。
  - `activity(int $limit = 10): Collection`：`reports`、`insights`、`action_items` 中 `agent` 不為 null 者，依 `created_at` 新到舊合併，每筆 `{when, agent, kind（報告／注意事項／待辦）, title, url}`。

頁面版面照 prototype ①：標題與副標（「6 位 AI 主管各管一塊…」）、右上權限徽章（`V2 標準版 · 權限 {L0|L1}`）、CEO 摘要卡（一句話＋下週前三＋「需要你決定 · N 件」＋連結到該份週報的 `ReportResource` view）、分組卡片（頭像圓＝`initial()`＋`hex()`、名字、職稱、燈號徽章文字、headline、cadence、上次報告日期；整張卡連到 Task 7 的頁面）、最近動態列表。燈號一定要有文字，不能只靠顏色。

- [ ] **Step 1: 寫失敗測試**

```php
// AgentTeamTest
it('reads each card from the right report and tolerates bad snapshots', function () {
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'cfo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'red', 'headline' => '長照期中款逾期 32 天']]]);
    Report::factory()->create(['type' => ReportType::AgentBrief, 'agent' => 'coo', 'period_start' => '2026-11-23',
        'metrics_snapshot' => ['brief' => ['status' => 'purple']]]);
    $team = app(AgentTeam::class);

    expect($team->card(AgentRole::Cfo))->status->toBe('red')->headline->toBe('長照期中款逾期 32 天');
    expect($team->card(AgentRole::Coo))->status->toBeNull()->headline->toBeNull();
    expect($team->card(AgentRole::Cto))->report->toBeNull();
});

it('lists only agent-authored activity, newest first', function () {
    Insight::factory()->create(['agent' => null, 'title' => '規則引擎寫的']);
    $this->travel(1)->minutes(); Insight::factory()->create(['agent' => 'cfo', 'title' => '長照逾期']);
    $this->travel(1)->minutes(); ActionItem::factory()->create(['agent' => 'coo', 'title' => '請文豪先驗收']);

    expect(app(AgentTeam::class)->activity()->pluck('title')->all())->toBe(['請文豪先驗收', '長照逾期']);
});

// AgentTeamPageTest
it('explains itself before any agent has reported', function () {
    $this->get(AgentTeamPage::getUrl())->assertOk()->assertSee(['還沒有主管報告', '尚未報告', '權限 L0']);
});

it('shows the CEO summary and every agent card in roster order', function () {
    // 建一份帶 ceo snapshot 的 weekly_company（headline、plan 3 項、decisions 2 項）＋ cfo 紅燈分報告
    Livewire::test(AgentTeamPage::class)
        ->assertSeeInOrder(['啟航', '現金安全', '需要你決定 · 2 件', '董事會', '鎮遠', '執行長', '啟航', '各部門主管', '金算', '需處理', '如期', '鐵衛', '拓客'])
        ->assertDontSeeHtml('<script>alert(1)</script>'); // headline 帶 script 時要被跳脫
});
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 實作 `AgentTeam` 服務、頁面類別、blade**（樣式比照 `filament.pages.advisor.index`）
- [ ] **Step 4: 跑測試確認通過；`tests/Feature/Filament/ResourceListPagesTest.php`、`AdminPanelTest.php` 也要過**
- [ ] **Step 5: Commit** `git commit -m "AI team: AI 經營團隊 page with roster, CEO summary and activity"`

---

### Task 7: 主管個人頁（prototype ③）

**Files:**
- Create: `app/Filament/Pages/AgentProfile.php`（slug `agent-team/profile`，`shouldRegisterNavigation() = false`，`#[Url] public string $agent = 'cfo'`）
- Create: `resources/views/filament/pages/agent-team/profile.blade.php`
- Modify: `app/Domain/Agents/AgentTeam.php`（加 `history(AgentRole $agent, int $limit = 8): Collection<Report>` 與 `writtenBy(AgentRole $agent, int $days = 14): Collection`，後者沿用 `activity()` 的形狀篩單一主管）
- Test: `tests/Feature/Filament/AgentProfilePageTest.php`

**Interfaces:**
- Consumes: `AgentTeam::card()`、`activity()` 形狀（Task 6）
- Produces: `AgentProfile::getUrl(['agent' => 'cfo'])`，Task 6 的卡片連到這裡。

版面照 prototype ③，**權限區塊唯讀**：顯示目前等級與 L0～L3 說明，不提供切換（要改就改 env，畫面上寫明這點）。區塊：頭像／名字／職稱／燈號／個性／負責範圍／排程；最新報告（`findings`、`recommendations`、body 全文）；最近 14 天寫進 infolink 的東西；可用工具（`tools()`）；過去報告（日期＋燈號＋headline，連到 `ReportResource` view）。`agent` 不是 enum 值時回 404。

- [ ] **Step 1: 寫失敗測試**

```php
it('shows one agent with its latest brief, history and tools', function () {
    // cfo 兩份分報告（W47 黃、W48 紅）＋ 一筆 agent=cfo 的 insight
    Livewire::withQueryParams(['agent' => 'cfo'])->test(AgentProfile::class)
        ->assertSeeInOrder(['金算', 'CFO 財務長', '需處理', '保守', 'W48', '長照期中款逾期'])
        ->assertSee(['list_receivables', '權限 L0', 'AGENT_TEAM_PERMISSION']);
});

it('404s for an unknown agent', function () {
    $this->get(AgentProfile::getUrl(['agent' => 'cmo']))->assertNotFound();
});
```

- [ ] **Step 2: 跑測試確認失敗**
- [ ] **Step 3: 實作**
- [ ] **Step 4: 跑測試確認通過**
- [ ] **Step 5: Commit** `git commit -m "AI team: agent profile page"`

---

### Task 8: 排程（opt-in）與文件

**Files:**
- Modify: `scripts/claude-analysis.sh`
- Create: `scripts/agent-team.sh`
- Create: `scripts/launchd/tw.infolink.agent-team.plist`（週日 21:00，呼叫 `scripts/agent-team.sh`）、`scripts/launchd/tw.infolink.board-monthly.plist`（每月 2 日 09:30，呼叫 `claude-analysis.sh board-monthly`）
- Modify: `scripts/install-launchd.sh`（加 `--with-agent-team`；`--uninstall` 也要移除這兩個）
- Modify: `docs/03-integration.md` §5（排程表加兩列與權限開關說明）

**Interfaces:**
- `claude-analysis.sh [--dry-run] agent-brief <cfo|coo|cto|cso>`：`PROMPT_ARGS={"agent":"<x>","week":"<今天>"}`；LOG／LOCK 名稱用 `agent-brief-<x>`；第二個參數缺或不合法 → exit 2 並印 usage。
- `claude-analysis.sh [--dry-run] board-monthly`：`PROMPT_ARGS={"month":"<上個月 YYYY-MM>"}`。
- `scripts/agent-team.sh [--dry-run]`：依序跑 cfo、coo、cto、cso 四個 `agent-brief`（一個失敗不擋下一個），最後 exit code = 失敗數是否 > 0；`--dry-run` 透傳。
- `install-launchd.sh`：不帶參數時行為不變（**不裝**兩個新 agent）；`--with-agent-team` 才多裝。

- [ ] **Step 1: 驗證 dry run 失敗**：`bash scripts/claude-analysis.sh --dry-run agent-brief cfo` → 預期 `unknown argument`
- [ ] **Step 2: 實作 `claude-analysis.sh` 兩個新 job**
- [ ] **Step 3: 驗證 dry run**（app 要在跑）：
  - `bash scripts/claude-analysis.sh --dry-run agent-brief cfo` → 印出的 prompt 前 25 行含「金算」與「本週權限 L0」
  - `bash scripts/claude-analysis.sh --dry-run agent-brief ceo` → exit 2
  - `bash scripts/claude-analysis.sh --dry-run board-monthly` → prompt 含「鎮遠」
- [ ] **Step 4: 實作 `agent-team.sh`、兩個 plist、`install-launchd.sh`**；`plutil -lint scripts/launchd/*.plist` 全部 OK；`bash scripts/agent-team.sh --dry-run` 印出四段 dry run
- [ ] **Step 5: 更新 `docs/03-integration.md`**
- [ ] **Step 6: Commit** `git commit -m "AI team: opt-in launchd schedules for agent briefs and board review"`

**上線（不在 subagent 範圍，等 Kenneth 說 go）：** `php artisan migrate`（Postgres 正式庫）→ `bash scripts/claude-analysis.sh agent-brief cfo` 手動跑一次看品質 → `scripts/install-launchd.sh --with-agent-team` → 兩週後評估，再把 `.env` 改成 `AGENT_TEAM_PERMISSION=L1`。

---

## 不在本計畫內（之後的版本）

- V3：律辰、小聯、反方三位，提案核准／否決流程（prototype ② 的按鈕）、L2 對外草稿。
- 手機推播格式改版（prototype ④）：本計畫沿用現有 `weekly_company` 推播。
- 「立即開會」按鈕從 app 觸發排程。
