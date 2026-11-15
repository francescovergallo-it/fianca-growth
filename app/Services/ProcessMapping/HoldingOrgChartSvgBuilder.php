<?php

namespace App\Services\ProcessMapping;

class HoldingOrgChartSvgBuilder
{
    private const COLUMN_WIDTH = 400;

    private const COLUMN_GAP = 40;

    private const MARGIN_X = 50;

    private const DEPT_ORDER = ['DIR', 'TES', 'CGE', 'CCA', 'UGA', 'GOC', 'TEC', 'SIC', 'RES', 'GEN'];

    /** @var array<string, array{fill: string, stroke: string, person_fill: string, person_stroke: string}> */
    private const COMPANY_STYLES = [
        'DBR' => ['fill' => '#90CAF9', 'stroke' => '#1976D2', 'person_fill' => '#E3F2FD', 'person_stroke' => '#64B5F6'],
        'FBI' => ['fill' => '#A5D6A7', 'stroke' => '#388E3C', 'person_fill' => '#E8F5E9', 'person_stroke' => '#81C784'],
        '2F' => ['fill' => '#FFCC80', 'stroke' => '#F57C00', 'person_fill' => '#FFF3E0', 'person_stroke' => '#FFB74D'],
    ];

    public function build(array $context): ?string
    {
        $holdingName = (string) data_get($context, 'holding_structure.holding_name', 'Gruppo DBR (Holding)');
        $tree = data_get($context, 'companies_tree', []);

        if (! is_array($tree) || $tree === []) {
            return null;
        }

        $companyKeys = ['DBR', 'FBI', '2F'];
        $columns = [];
        $maxColumnHeight = 0;

        foreach ($companyKeys as $index => $key) {
            $company = is_array($tree[$key] ?? null) ? $tree[$key] : null;
            if (! $company) {
                continue;
            }

            $column = $this->buildCompanyColumn($key, $company, $index);
            $columns[] = $column;
            $maxColumnHeight = max($maxColumnHeight, $column['height']);
        }

        if ($columns === []) {
            return null;
        }

        $totalWidth = self::MARGIN_X * 2 + count($columns) * self::COLUMN_WIDTH + max(0, count($columns) - 1) * self::COLUMN_GAP;
        $holdingY = 30;
        $leaderY = 92;
        $companiesY = 168;
        $contentStartY = 256;
        $totalHeight = $contentStartY + $maxColumnHeight + 60;

        $holdingCenterX = (int) ($totalWidth / 2);
        $holdingWidth = min(520, $totalWidth - 100);
        $hx = $holdingCenterX - (int) ($holdingWidth / 2);

        $leader = is_array($context['holding_leader'] ?? null) ? $context['holding_leader'] : null;
        $leaderWidth = min(460, $totalWidth - 120);
        $lx = $holdingCenterX - (int) ($leaderWidth / 2);

        $parts = [];
        $parts[] = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$totalWidth.'" height="'.$totalHeight.'" viewBox="0 0 '.$totalWidth.' '.$totalHeight.'">';
        $parts[] = '<defs><filter id="shadow" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="1" dy="2" stdDeviation="2" flood-color="rgba(0,0,0,0.15)"/></filter></defs>';
        $parts[] = '<style>'
            .'.holding-box{fill:#BDBDBD;stroke:#757575;stroke-width:2;filter:url(#shadow)}'
            .'.holding-text{font-family:Arial,sans-serif;font-size:18px;font-weight:bold;fill:#212121;text-anchor:middle}'
            .'.leader-box{fill:#ECEFF1;stroke:#455A64;stroke-width:2;filter:url(#shadow)}'
            .'.leader-name{font-family:Arial,sans-serif;font-size:15px;font-weight:bold;fill:#1B5E20;text-anchor:middle}'
            .'.leader-role{font-family:Arial,sans-serif;font-size:11px;fill:#37474F;text-anchor:middle}'
            .'.company-text{font-family:Arial,sans-serif;font-size:14px;font-weight:bold;fill:#212121;text-anchor:middle}'
            .'.dept-text{font-family:Arial,sans-serif;font-size:12px;font-weight:bold;fill:#424242;text-anchor:middle}'
            .'.person-name{font-family:Arial,sans-serif;font-size:12px;font-weight:bold;fill:#212121}'
            .'.person-role{font-family:Arial,sans-serif;font-size:11px;fill:#424242}'
            .'.person-codes{font-family:Arial,sans-serif;font-size:10px;fill:#616161}'
            .'.line{stroke:#757575;stroke-width:1.5;fill:none}'
            .'</style>';

        $parts[] = '<rect x="'.$hx.'" y="'.$holdingY.'" width="'.$holdingWidth.'" height="48" rx="6" class="holding-box"/>';
        $parts[] = '<text x="'.$holdingCenterX.'" y="'.($holdingY + 30).'" class="holding-text">'.$this->esc($holdingName).'</text>';

        $holdingBottom = $holdingY + 48;
        $leaderBottom = $holdingBottom;

        if ($leader) {
            $parts[] = '<path d="M'.$holdingCenterX.' '.$holdingBottom.' V'.($leaderY - 8).'" class="line"/>';
            $parts[] = '<rect x="'.$lx.'" y="'.$leaderY.'" width="'.$leaderWidth.'" height="52" rx="6" class="leader-box"/>';
            $parts[] = '<text x="'.$holdingCenterX.'" y="'.($leaderY + 22).'" class="leader-name">'.$this->esc((string) ($leader['full_name'] ?? '')).'</text>';
            $parts[] = '<text x="'.$holdingCenterX.'" y="'.($leaderY + 40).'" class="leader-role">'.$this->esc((string) ($leader['role'] ?? '')).'</text>';
            $leaderBottom = $leaderY + 52;
        }

        foreach ($columns as $column) {
            $cx = $column['x'];
            $centerX = $cx + (int) (self::COLUMN_WIDTH / 2);
            $style = self::COMPANY_STYLES[$column['key']] ?? self::COMPANY_STYLES['DBR'];

            $parts[] = '<path d="M'.$holdingCenterX.' '.$leaderBottom.' V'.($companiesY - 8).' H'.$centerX.' V'.$companiesY.'" class="line"/>';
            $parts[] = '<rect x="'.$cx.'" y="'.$companiesY.'" width="'.self::COLUMN_WIDTH.'" height="44" rx="5" fill="'.$style['fill'].'" stroke="'.$style['stroke'].'" stroke-width="2" filter="url(#shadow)"/>';
            $parts[] = '<text x="'.$centerX.'" y="'.($companiesY + 27).'" class="company-text">'.$this->esc($column['label']).'</text>';
            $parts[] = '<path d="M'.$centerX.' '.($companiesY + 44).' V'.$contentStartY.'" class="line"/>';
            $parts = array_merge($parts, $column['svg_parts']);
        }

        $parts[] = '</svg>';

        return implode("\n", $parts);
    }

    /**
     * @param  array<string, mixed>  $company
     * @return array{key: string, label: string, x: int, height: int, svg_parts: list<string>}
     */
    private function buildCompanyColumn(string $key, array $company, int $index): array
    {
        $x = self::MARGIN_X + $index * (self::COLUMN_WIDTH + self::COLUMN_GAP);
        $style = self::COMPANY_STYLES[$key] ?? self::COMPANY_STYLES['DBR'];
        $label = (string) ($company['label'] ?? $key);
        $departments = is_array($company['departments'] ?? null) ? $company['departments'] : [];
        $contentStartY = 200;

        usort($departments, function (array $a, array $b): int {
            $oa = array_search((string) ($a['code'] ?? 'GEN'), self::DEPT_ORDER, true);
            $ob = array_search((string) ($b['code'] ?? 'GEN'), self::DEPT_ORDER, true);

            return ($oa === false ? 99 : $oa) <=> ($ob === false ? 99 : $ob);
        });

        $svgParts = [];
        $y = 0;
        $gap = 12;

        if ($departments === []) {
            $svgParts[] = $this->deptBlock($x, $contentStartY + $y, self::COLUMN_WIDTH, 'Organizzazione da completare', $style);
            $y += 35 + $gap;
            $svgParts[] = $this->emptyNoteBlock($x, $contentStartY + $y, self::COLUMN_WIDTH, 'Aggiungere schede processo per questa società');
            $y += 40 + $gap;
        }

        foreach ($departments as $department) {
            $deptName = (string) ($department['name'] ?? $department['code'] ?? 'Reparto');
            $operators = is_array($department['operators'] ?? null) ? $department['operators'] : [];

            $svgParts[] = $this->deptBlock($x, $contentStartY + $y, self::COLUMN_WIDTH, $deptName, $style);
            $y += 35 + 8;

            if ($operators === []) {
                $svgParts[] = $this->emptyNoteBlock($x, $contentStartY + $y, self::COLUMN_WIDTH, 'Nessun operatore in questo reparto');
                $y += 36 + $gap;

                continue;
            }

            foreach ($operators as $operator) {
                $role = (string) ($operator['display_role'] ?? $operator['role'] ?? '');
                $lines = $this->wrapText($role, 46);
                $codes = (string) ($operator['process_codes'] ?? '');
                $personHeight = max(58, 34 + count($lines) * 13 + ($codes !== '' ? 14 : 0));

                $svgParts[] = $this->personBlock(
                    $x,
                    $contentStartY + $y,
                    self::COLUMN_WIDTH,
                    $personHeight,
                    (string) ($operator['full_name'] ?? ''),
                    $lines,
                    $codes,
                    $style
                );
                $y += $personHeight + 8;
            }

            $y += $gap;
        }

        return [
            'key' => $key,
            'label' => $label,
            'x' => $x,
            'height' => $y,
            'svg_parts' => $svgParts,
        ];
    }

    /**
     * @param  array{fill: string, stroke: string, person_fill: string, person_stroke: string}  $style
     */
    private function deptBlock(int $x, int $y, int $width, string $title, array $style): string
    {
        $cx = $x + (int) ($width / 2);

        return '<rect x="'.$x.'" y="'.$y.'" width="'.$width.'" height="35" rx="4" fill="#ECEFF1" stroke="#90A4AE" stroke-width="1" filter="url(#shadow)"/>'
            .'<text x="'.$cx.'" y="'.($y + 22).'" class="dept-text">'.$this->esc($title).'</text>';
    }

    /**
     * @param  list<string>  $roleLines
     * @param  array{fill: string, stroke: string, person_fill: string, person_stroke: string}  $style
     */
    private function personBlock(
        int $x,
        int $y,
        int $width,
        int $height,
        string $name,
        array $roleLines,
        string $codes,
        array $style
    ): string {
        $out = '<rect x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" rx="4" fill="'.$style['person_fill'].'" stroke="'.$style['person_stroke'].'" stroke-width="1" filter="url(#shadow)"/>';
        $out .= '<text x="'.($x + 10).'" y="'.($y + 18).'" class="person-name">'.$this->esc($name).'</text>';

        $lineY = $y + 34;
        foreach ($roleLines as $line) {
            $out .= '<text x="'.($x + 10).'" y="'.$lineY.'" class="person-role">'.$this->esc($line).'</text>';
            $lineY += 13;
        }

        if ($codes !== '') {
            $out .= '<text x="'.($x + 10).'" y="'.($y + $height - 8).'" class="person-codes">'.$this->esc($codes).'</text>';
        }

        return $out;
    }

    private function emptyNoteBlock(int $x, int $y, int $width, string $text): string
    {
        $cx = $x + (int) ($width / 2);

        return '<text x="'.$cx.'" y="'.($y + 16).'" class="person-role" text-anchor="middle" font-style="italic">'.$this->esc($text).'</text>';
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, int $maxChars): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if ($text === '') {
            return [''];
        }

        $words = explode(' ', $text);
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;
            if (mb_strlen($candidate) <= $maxChars) {
                $current = $candidate;

                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
            $current = $word;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return array_slice($lines, 0, 3);
    }
}
