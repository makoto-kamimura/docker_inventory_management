<?php

namespace App\Mcp\Tools;

use App\Mcp\Tool;
use App\Models\User;
use App\Services\Inventory\Timeseries;

class GetTimeseries extends Tool
{
    public function name(): string
    {
        return 'get_timeseries';
    }

    public function title(): string
    {
        return '在庫数・補充金額の推移';
    }

    public function description(): string
    {
        return '在庫数（各時点の水準）か補充金額（期間ごとの合計）の推移を、日ごと（直近 30 日）・月ごと（直近 12 か月）、全体・カテゴリ別で返す。'.self::UNTRUSTED;
    }

    protected function properties(): array
    {
        return [
            'period' => ['type' => 'string', 'enum' => ['daily', 'monthly'], 'default' => 'daily'],
            'group' => ['type' => 'string', 'enum' => ['total', 'category'], 'default' => 'total'],
            'metric' => ['type' => 'string', 'enum' => ['stock', 'amount'], 'default' => 'stock', 'description' => 'stock は在庫数、amount は補充金額（円）'],
        ];
    }

    public function outputSchema(): array
    {
        return self::obj([
            'labels' => self::listOf(self::STR),
            'series' => self::listOf(self::obj(['name' => self::STR, 'values' => self::listOf(self::INT)])),
        ]);
    }

    public function handle(array $args, User $user): array
    {
        return Timeseries::build($args['period'] ?? 'daily', $args['group'] ?? 'total', $args['metric'] ?? 'stock');
    }
}
