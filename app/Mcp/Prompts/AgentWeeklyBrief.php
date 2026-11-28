<?php

namespace App\Mcp\Prompts;

use App\Enums\AgentRole;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('agent-brief')]
#[Description('AI 經營團隊（每週）：財務長／營運長／技術長／業務長各自看自己負責的面向 → 燈號、現況、建議與需要 Kenneth 決定的事 → save_report(agent_brief)。顯示在「AI 團隊」頁，並由 CEO 週報彙整。')]
class AgentWeeklyBrief extends InfolinkPrompt
{
    public function handle(Request $request): Response
    {
        $validated = $request->validate([
            'agent' => ['required', 'in:'.implode(',', array_map(fn (AgentRole $role): string => $role->value, AgentRole::briefWriters()))],
            'week' => ['nullable', 'date_format:Y-m-d'],
        ], [
            'agent.required' => 'agent is required.',
            'agent.in' => 'agent must be one of: '.implode(', ', array_map(fn (AgentRole $role): string => $role->value, AgentRole::briefWriters())).'.',
            'week.date_format' => 'week must be YYYY-MM-DD.',
        ]);

        $role = AgentRole::from($validated['agent']);
        $monday = $this->parseDate($validated['week'] ?? null, today()->toImmutable())->startOfWeek()->toDateString();
        $prevSunday = CarbonImmutable::parse($monday)->subDay()->toDateString();
        $tools = collect($role->tools())->map(fn (string $tool): string => "`{$tool}`")->implode('、');
        $permission = $this->permissionSection($role);
        $caveats = $this->domainCaveats();

        return Response::text(<<<MARKDOWN
        # 聯騰資訊 AI 經營團隊週報：{$role->title()}「{$role->personName()}」（週一 {$monday}）

        你是聯騰資訊的{$role->title()}「{$role->personName()}」。個性：{$role->personality()}。負責：{$role->charter()}。

        你要為 CEO Kenneth 寫本週分報告，顯示在 app 的「AI 團隊」頁，並由 CEO 週報彙整。只用 infolink 工具與讀檔，不要改 vault、不要跑 shell。

        ## 步驟

        1. `get_briefing`：全貌與資料新鮮度。資料過期先記下來，並在引用該資料處註明「數字只到 X 日」。
        2. **必須實際呼叫**下列每個工具，不要只靠 `get_briefing`：{$tools}。
        3. `list_reports`（`type: agent_brief`、`agent: {$role->value}`、`to: {$prevSunday}`、`limit: 1`；只找上週或更早的，不要抓到本週這份）＋ `get_report` 讀上週那份：指出跟上週比變好或變壞的地方、上週的建議有沒有被執行。沒有上週的就略過。
        4. 判斷燈號與最該做的事。數字一律引用工具回傳值，不要自己估算；工具沒給的就說「沒有資料」。

        ## 報告格式（Markdown，繁體中文）

        - **第一行**：一句話總結（40 字內）。
        - `## 現況`：3–5 點，每點附數字（註明含稅／未稅與資料日期）。
        - `## 要注意`：風險、惡化的趨勢、數字之間的矛盾。沒有就寫「沒有特別要注意的」。
        - `## 建議`：可執行的下一步，具體到誰、做什麼、何時前。
        - `## 需要 Kenneth 決定`：只列真的需要他拍板的事，寫成選項與你的推薦；沒有就寫「本週沒有」。
        - 全文 400–900 字。語氣直接、就事論事。

        ## 燈號

        - `red`：本週就要處理，否則會直接影響現金、結案或對客戶的承諾。
        - `yellow`：有風險或趨勢在惡化，兩週內要有動作。
        - `green`：正常，照現在的做法即可。
        - 資料過期到無法判斷時用 `yellow`，並寫明「資料只到 X 日」。

        {$permission}

        {$caveats}

        ## 寫回

        - `save_report`：
          - `type: agent_brief`
          - `agent: {$role->value}`
          - `period_start: {$monday}`
          - `title: {$role->title()}週報 {$monday}`
          - `notify: false`
          - `body`：上面的 Markdown
          - `metrics_snapshot`：
          ```json
          {"brief": {"status": "red|yellow|green", "headline": "30 字內",
                     "findings": ["現況 3–5 點，附數字"], "recommendations": ["建議"],
                     "decisions": [{"title": "需要 Kenneth 決定的事", "why": "理由與數字", "recommend": "推薦選項"}]}}
          ```
          `decisions` 沒有就給空陣列。其餘引用到的指標值照常放在同一層。同一週重跑會覆蓋你自己的那一份。
        - **不要刪資料**。最後在對話中回覆報告的第一行。
        MARKDOWN);
    }

    /**
     * L1 only when the config says exactly 'L1'; anything else is L0.
     */
    protected function permissionSection(AgentRole $role): string
    {
        if (config('infolink.agents.permission') === 'L1') {
            return "本週權限 L1：可以 `raise_insight`／`create_action_item`，一律帶 `agent: {$role->value}`；先 `list_insights`／`list_action_items` 避免重複。";
        }

        return '本週權限 L0：**不要** `raise_insight`、`create_action_item`，發現的事寫在報告裡即可。';
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument('agent', '主管：cfo、coo、cto 或 cso。', required: true),
            new Argument('week', '該週任一天 YYYY-MM-DD，預設今天；會正規化成那週的週一。'),
        ];
    }
}
