<?php
/**
 * DMS - Zero-Dependency Pure PHP Vector PDF Generator & Customer Statement PDF Builders
 * Generates clean, printable, multi-page A4 PDF documents offline without external Composer packages.
 */

if (!defined('DMS_RUNNING')) {
    exit('Direct access not permitted.');
}

class DmsSimplePdf
{
    private float $pageW = 595.28; // A4 portrait width (pt)
    private float $pageH = 841.89; // A4 portrait height (pt)
    private float $marginL = 28.0;
    private float $marginR = 28.0;
    private float $marginT = 26.0;
    private float $marginB = 34.0;

    /** @var string[] */
    private array $pages = [];
    private int $currentPage = -1;
    private float $y = 0.0; // Current top-down cursor (0 = top of page, grows downward)
    private string $footerLeftText = '';

    public function __construct(string $footerLeftText = '')
    {
        $this->footerLeftText = $footerLeftText;
        $this->addPage();
    }

    public function contentWidth(): float
    {
        return $this->pageW - $this->marginL - $this->marginR;
    }

    public function marginLeft(): float
    {
        return $this->marginL;
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function setY(float $y): void
    {
        $this->y = $y;
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->currentPage = count($this->pages) - 1;
        $this->y = $this->marginT;
    }

    public function remainingHeight(): float
    {
        return ($this->pageH - $this->marginB) - $this->y;
    }

    /**
     * Convert UTF-8 string to safe WinAnsi/ASCII text and escape PDF parentheses/backslashes.
     */
    public static function cleanText(string $text): string
    {
        $replacements = [
            "\r\n" => ' ',
            "\n"   => ' ',
            "\r"   => ' ',
            "\t"   => ' ',
            '—'    => '-',
            '–'    => '-',
            '•'    => '*',
            '·'    => '*',
            '’'    => "'",
            '‘'    => "'",
            '“'    => '"',
            '”'    => '"',
            '…'    => '...',
            '→'    => '->',
            '←'    => '<-',
            "\xC2\xA0" => ' ',
        ];
        $text = strtr($text, $replacements);
        // Transliterate anything non-ASCII cleanly; fall back to stripping unrepresentable glyphs
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($ascii === false) {
            $ascii = preg_replace('/[^\x20-\x7E]/', '', $text);
        } else {
            $ascii = preg_replace('/[^\x20-\x7E]/', '', $ascii);
        }
        return trim(preg_replace('/\s+/', ' ', (string)$ascii));
    }

    private static function escapePdfString(string $text): string
    {
        $clean = self::cleanText($text);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    }

    /**
     * Approximate width of clean ASCII text in Helvetica at given font size.
     */
    public static function estimateTextWidth(string $text, float $fontSize, bool $bold = false): float
    {
        $clean = self::cleanText($text);
        $len = strlen($clean);
        if ($len === 0) {
            return 0.0;
        }
        $sum = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $ch = $clean[$i];
            if ($ch === ' ' || $ch === 'i' || $ch === 'l' || $ch === 'I' || $ch === '.' || $ch === ',' || $ch === ':' || $ch === ';' || $ch === '|' || $ch === '!') {
                $w = 0.28;
            } elseif ($ch === 'f' || $ch === 't' || $ch === 'r' || $ch === 'j' || $ch === '-' || $ch === '/' || $ch === '(' || $ch === ')') {
                $w = 0.34;
            } elseif ($ch === 'm' || $ch === 'w' || $ch === 'M' || $ch === 'W') {
                $w = 0.84;
            } elseif ($ch >= 'A' && $ch <= 'Z') {
                $w = 0.67;
            } elseif ($ch >= '0' && $ch <= '9') {
                $w = 0.56;
            } else {
                $w = 0.52;
            }
            $sum += $w;
        }
        return $sum * $fontSize * ($bold ? 1.05 : 1.0);
    }

    /**
     * Wrap clean text into lines that fit inside $maxWidth points.
     *
     * @return string[]
     */
    public static function wrapText(string $text, float $maxWidth, float $fontSize, bool $bold = false, int $maxLines = 4): array
    {
        $clean = self::cleanText($text);
        if ($clean === '') {
            return [''];
        }
        if (self::estimateTextWidth($clean, $fontSize, $bold) <= $maxWidth) {
            return [$clean];
        }

        $words = explode(' ', $clean);
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = ($current === '') ? $word : ($current . ' ' . $word);
            if (self::estimateTextWidth($candidate, $fontSize, $bold) <= $maxWidth) {
                $current = $candidate;
            } else {
                if ($current !== '') {
                    $lines[] = $current;
                    if (count($lines) >= $maxLines) {
                        break;
                    }
                    $current = $word;
                } else {
                    // Single long token -> hard slice
                    $current = $word;
                }
                while (self::estimateTextWidth($current, $fontSize, $bold) > $maxWidth && strlen($current) > 3) {
                    $slice = self::fitLine($current, $maxWidth, $fontSize, $bold, false);
                    $lines[] = $slice;
                    if (count($lines) >= $maxLines) {
                        $current = '';
                        break 2;
                    }
                    $current = ltrim(substr($current, strlen($slice)));
                }
            }
        }
        if ($current !== '' && count($lines) < $maxLines) {
            $lines[] = $current;
        }

        if (count($lines) === $maxLines) {
            $lines[$maxLines - 1] = self::fitLine($lines[$maxLines - 1], $maxWidth, $fontSize, $bold, false);
        }

        return $lines;
    }

    public static function fitLine(string $text, float $maxWidth, float $fontSize, bool $bold = false, bool $ellipsis = true): string
    {
        $clean = self::cleanText($text);
        if (self::estimateTextWidth($clean, $fontSize, $bold) <= $maxWidth) {
            return $clean;
        }
        $suffix = $ellipsis ? '...' : '';
        while (strlen($clean) > 1 && self::estimateTextWidth($clean . $suffix, $fontSize, $bold) > $maxWidth) {
            $clean = substr($clean, 0, -1);
        }
        return rtrim($clean) . $suffix;
    }

    private function toPdfY(float $topDownY): float
    {
        return $this->pageH - $topDownY;
    }

    private function appendCmd(string $cmd): void
    {
        $this->pages[$this->currentPage] .= $cmd . "\n";
    }

    public function drawRect(float $x, float $topY, float $w, float $h, ?array $fillRgb = null, ?array $strokeRgb = null, float $lineWidth = 0.5): void
    {
        $py = $this->toPdfY($topY + $h);
        $this->appendCmd('q');
        if ($fillRgb !== null) {
            $this->appendCmd(sprintf('%.3F %.3F %.3F rg', $fillRgb[0], $fillRgb[1], $fillRgb[2]));
        }
        if ($strokeRgb !== null) {
            $this->appendCmd(sprintf('%.2F w %.3F %.3F %.3F RG', $lineWidth, $strokeRgb[0], $strokeRgb[1], $strokeRgb[2]));
        }
        $op = ($fillRgb !== null && $strokeRgb !== null) ? 'B' : ($fillRgb !== null ? 'f' : 'S');
        $this->appendCmd(sprintf('%.2F %.2F %.2F %.2F re %s', $x, $py, $w, $h, $op));
        $this->appendCmd('Q');
    }

    public function drawLine(float $x1, float $topY1, float $x2, float $topY2, array $rgb = [0.85, 0.88, 0.92], float $width = 0.5): void
    {
        $this->appendCmd(sprintf(
            "q %.2F w %.3F %.3F %.3F RG %.2F %.2F m %.2F %.2F l S Q",
            $width,
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $x1,
            $this->toPdfY($topY1),
            $x2,
            $this->toPdfY($topY2)
        ));
    }

    public function drawText(
        float $x,
        float $baselineTopY,
        string $text,
        float $fontSize = 9.0,
        bool $bold = false,
        array $rgb = [0.10, 0.14, 0.20],
        string $align = 'L',
        ?float $boxWidth = null
    ): void {
        $clean = self::cleanText($text);
        if ($clean === '') {
            return;
        }
        if ($boxWidth !== null && $boxWidth > 0) {
            $clean = self::fitLine($clean, $boxWidth, $fontSize, $bold);
        }
        $textW = self::estimateTextWidth($clean, $fontSize, $bold);
        $drawX = $x;
        if ($boxWidth !== null) {
            if ($align === 'R') {
                $drawX = $x + max(0.0, $boxWidth - $textW);
            } elseif ($align === 'C') {
                $drawX = $x + max(0.0, ($boxWidth - $textW) / 2.0);
            }
        }
        $fontRef = $bold ? '/F2' : '/F1';
        $py = $this->toPdfY($baselineTopY);
        $esc = self::escapePdfString($clean);

        $this->appendCmd(sprintf(
            "BT %s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET",
            $fontRef,
            $fontSize,
            $rgb[0],
            $rgb[1],
            $rgb[2],
            $drawX,
            $py,
            $esc
        ));
    }

    /**
     * Render raw binary PDF output with page footers stamped on every page.
     */
    public function output(): string
    {
        $totalPages = count($this->pages);
        $finalPages = [];

        foreach ($this->pages as $idx => $stream) {
            $pageNum = $idx + 1;
            $savedPage = $this->currentPage;
            $this->currentPage = $idx;
            $footerY = $this->pageH - 22.0;
            $this->drawLine($this->marginL, $footerY - 7.0, $this->pageW - $this->marginR, $footerY - 7.0, [0.85, 0.88, 0.92], 0.5);
            if ($this->footerLeftText !== '') {
                $this->drawText($this->marginL, $footerY + 3.0, $this->footerLeftText, 7.5, false, [0.45, 0.50, 0.58], 'L', 360.0);
            }
            $this->drawText($this->marginL, $footerY + 3.0, "Page {$pageNum} of {$totalPages}", 7.5, true, [0.35, 0.40, 0.48], 'R', $this->contentWidth());
            $finalPages[$idx] = $this->pages[$idx];
            $this->currentPage = $savedPage;
        }

        // PDF Object IDs:
        // 1: Catalog, 2: Pages, 3: Font Helvetica (/F1), 4: Font Helvetica-Bold (/F2)
        // Each page i (0-based): Page object = 5 + i*2, Content stream = 6 + i*2
        $objects = [];
        $pageRefs = [];
        for ($i = 0; $i < $totalPages; $i++) {
            $pageObjId = 5 + ($i * 2);
            $contentObjId = $pageObjId + 1;
            $pageRefs[] = "{$pageObjId} 0 R";

            $stream = $finalPages[$i];
            $objects[$pageObjId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentObjId} 0 R >>";
            $objects[$contentObjId] = "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}endstream";
        }

        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $pageRefs) . "] /Count {$totalPages} >>";
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $maxId = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxId + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

        return $pdf;
    }
}

/**
 * Render top branded header block onto $pdf and advance $y cursor.
 */
function dms_pdf_draw_company_banner(DmsSimplePdf $pdf, string $reportTitle, string $reportSub = ''): void
{
    $left = $pdf->marginLeft();
    $w    = $pdf->contentWidth();
    $top  = $pdf->getY();

    $companyName = get_setting('distributor_name', defined('CLIENT_NAME') ? CLIENT_NAME : 'Distribution Management System');
    $companySub  = trim(implode('  |  ', array_filter([
        trim((string)get_setting('distributor_phone', '')),
        trim((string)get_setting('distributor_address', '')),
    ])));

    $bannerH = 48.0;
    $pdf->drawRect($left, $top, $w, $bannerH, [0.075, 0.165, 0.290]);

    $pdf->drawText($left + 12, $top + 19, $companyName, 14.0, true, [1, 1, 1], 'L', 310.0);
    if ($companySub !== '') {
        $pdf->drawText($left + 12, $top + 33, $companySub, 8.0, false, [0.80, 0.86, 0.94], 'L', 310.0);
    } else {
        $pdf->drawText($left + 12, $top + 33, 'Distribution Management System', 8.0, false, [0.80, 0.86, 0.94], 'L', 310.0);
    }

    $pdf->drawText($left + $w - 220, $top + 18, $reportTitle, 11.0, true, [0.98, 0.84, 0.25], 'R', 208.0);
    if ($reportSub !== '') {
        $pdf->drawText($left + $w - 220, $top + 30, $reportSub, 7.5, false, [0.85, 0.90, 0.96], 'R', 208.0);
    }
    $pdf->drawText($left + $w - 220, $top + 41, 'Generated: ' . date('d-m-Y h:i A'), 7.0, false, [0.75, 0.82, 0.90], 'R', 208.0);

    $pdf->setY($top + $bannerH + 10.0);
}

/**
 * Draw a compact row of KPI summary boxes across the content width.
 *
 * @param array<int, array{label:string, value:string, rgb?:array}> $cards
 */
function dms_pdf_draw_kpi_strip(DmsSimplePdf $pdf, array $cards): void
{
    $count = count($cards);
    if ($count === 0) {
        return;
    }
    $left = $pdf->marginLeft();
    $w    = $pdf->contentWidth();
    $gap  = 6.0;
    $cardW = ($w - ($gap * ($count - 1))) / $count;
    $cardH = 34.0;
    $y    = $pdf->getY();

    foreach ($cards as $i => $c) {
        $cx = $left + ($i * ($cardW + $gap));
        $pdf->drawRect($cx, $y, $cardW, $cardH, [0.97, 0.98, 0.99], [0.84, 0.87, 0.91], 0.6);
        $pdf->drawText($cx + 7, $y + 12, (string)$c['label'], 7.2, false, [0.40, 0.45, 0.52], 'L', $cardW - 14);
        $valRgb = $c['rgb'] ?? [0.08, 0.14, 0.22];
        $pdf->drawText($cx + 7, $y + 26, (string)$c['value'], 10.0, true, $valRgb, 'L', $cardW - 14);
    }

    $pdf->setY($y + $cardH + 10.0);
}

/**
 * Build PDF bytes & metadata for the Parties Credit (Market Debtors) summary list,
 * respecting all active filters and SRO / Order Booker isolation.
 *
 * @return array{filename:string, title:string, count:int, bytes:string}
 */
function build_parties_credit_pdf(array $opts = []): array
{
    $scopedBookerId = function_exists('get_scoped_booker_id') ? get_scoped_booker_id() : 0;
    $areaFilter     = (int)($opts['area_id'] ?? 0);
    $bookerFilter   = ($scopedBookerId !== 0) ? max(0, $scopedBookerId) : (int)($opts['booker_id'] ?? 0);
    $balanceFilter  = (string)($opts['balance_type'] ?? 'all_balances');
    $searchQuery    = trim((string)($opts['q'] ?? ''));

    $sql = "
        SELECT
            c.id, c.customer_code, c.shop_name, c.owner_name, c.phone, c.address,
            c.current_balance, a.area_name, b.booker_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        LEFT JOIN bookers b ON b.id = c.booker_id
        WHERE c.is_deleted = 0
    ";
    $params = [];
    $sql .= apply_customer_booker_scope_sql('c', $params, $scopedBookerId);

    if ($balanceFilter === 'debit_only') {
        $sql .= " AND c.current_balance > 0";
    } elseif ($balanceFilter === 'credit_only') {
        $sql .= " AND c.current_balance < 0";
    } elseif ($balanceFilter === 'all_customers') {
        // All non-deleted parties
    } else {
        $balanceFilter = 'all_balances';
        $sql .= " AND c.current_balance != 0";
    }

    if ($areaFilter > 0) {
        $sql .= " AND c.area_id = ?";
        $params[] = $areaFilter;
    }
    if ($scopedBookerId === 0 && $bookerFilter > 0) {
        $sql .= " AND c.booker_id = ?";
        $params[] = $bookerFilter;
    }
    if ($searchQuery !== '') {
        $like = '%' . $searchQuery . '%';
        $sql .= " AND (c.shop_name LIKE ? OR c.owner_name LIKE ? OR c.customer_code LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR a.area_name LIKE ? OR b.booker_name LIKE ?)";
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }

    $sql .= " ORDER BY c.current_balance DESC, c.shop_name ASC";
    $rows = db_fetch_all($sql, $params);

    $totalNet = 0.0;
    $totalReceivables = 0.0;
    $totalAdvances = 0.0;
    foreach ($rows as $r) {
        $bal = (float)$r['current_balance'];
        $totalNet += $bal;
        if ($bal > 0) {
            $totalReceivables += $bal;
        } elseif ($bal < 0) {
            $totalAdvances += abs($bal);
        }
    }

    $bookerLabel = 'All Bookers';
    if ($scopedBookerId < 0) {
        $bookerLabel = 'No Booker Linked';
    } elseif ($bookerFilter > 0) {
        $bkName = db_fetch_val("SELECT booker_name FROM bookers WHERE id = ?", [$bookerFilter]);
        $bookerLabel = $bkName ? (string)$bkName : ('Booker #' . $bookerFilter);
    }

    $areaLabel = 'All Areas';
    if ($areaFilter > 0) {
        $arName = db_fetch_val("SELECT area_name FROM areas WHERE id = ?", [$areaFilter]);
        $areaLabel = $arName ? (string)$arName : ('Area #' . $areaFilter);
    }

    $balLabels = [
        'all_balances'  => 'Non-Zero Balances',
        'debit_only'    => 'Market Debtors (Dr > 0)',
        'credit_only'   => 'Advances (Cr < 0)',
        'all_customers' => 'All Customers',
    ];

    $company = get_setting('distributor_name', defined('CLIENT_NAME') ? CLIENT_NAME : 'DMS');
    $pdf = new DmsSimplePdf(DmsSimplePdf::cleanText($company) . '  |  Market Debtors Report');

    dms_pdf_draw_company_banner($pdf, 'PARTIES CREDIT REPORT', "Booker: {$bookerLabel}");

    // Filter summary strip
    $left = $pdf->marginLeft();
    $w = $pdf->contentWidth();
    $fy = $pdf->getY();
    $pdf->drawRect($left, $fy, $w, 20.0, [0.94, 0.96, 0.99], [0.82, 0.86, 0.92], 0.5);
    $filterLine = "Booker: {$bookerLabel}   |   Area: {$areaLabel}   |   View: " . ($balLabels[$balanceFilter] ?? 'Non-Zero');
    if ($searchQuery !== '') {
        $filterLine .= "   |   Search: {$searchQuery}";
    }
    $pdf->drawText($left + 8, $fy + 13, $filterLine, 8.0, true, [0.16, 0.24, 0.36], 'L', $w - 16);
    $pdf->setY($fy + 27.0);

    dms_pdf_draw_kpi_strip($pdf, [
        ['label' => 'Total Parties', 'value' => (string)count($rows)],
        ['label' => 'Receivable / Udhaar (Dr)', 'value' => format_currency($totalReceivables), 'rgb' => [0.72, 0.11, 0.11]],
        ['label' => 'Advance / Credit (Cr)', 'value' => format_currency($totalAdvances), 'rgb' => [0.11, 0.31, 0.75]],
        ['label' => 'Net Market Balance', 'value' => format_currency($totalNet), 'rgb' => $totalNet >= 0 ? [0.08, 0.14, 0.22] : [0.11, 0.31, 0.75]],
    ]);

    // Columns sum = 539.28 pt
    $cols = [
        ['title' => '#',               'w' => 24.0,  'align' => 'C'],
        ['title' => 'Shop / Retailer', 'w' => 145.0, 'align' => 'L'],
        ['title' => 'Booker',          'w' => 76.0,  'align' => 'L'],
        ['title' => 'Area / Route',    'w' => 76.0,  'align' => 'L'],
        ['title' => 'Address / Phone', 'w' => 126.0, 'align' => 'L'],
        ['title' => 'Balance (' . DEFAULT_CURRENCY . ')', 'w' => 92.28, 'align' => 'R'],
    ];

    $drawHeader = static function () use ($pdf, $left, $w, $cols): void {
        $hy = $pdf->getY();
        $pdf->drawRect($left, $hy, $w, 20.0, [0.18, 0.24, 0.33]);
        $cx = $left;
        foreach ($cols as $col) {
            $pad = ($col['align'] === 'R') ? 4.0 : 4.0;
            $pdf->drawText($cx + $pad, $hy + 13.0, $col['title'], 8.0, true, [1, 1, 1], $col['align'], $col['w'] - 8.0);
            $cx += $col['w'];
        }
        $pdf->setY($hy + 20.0);
    };

    $drawHeader();

    if (empty($rows)) {
        $ry = $pdf->getY();
        $pdf->drawRect($left, $ry, $w, 26.0, [1, 1, 1], [0.88, 0.90, 0.94], 0.5);
        $pdf->drawText($left, $ry + 16.0, 'No customers match the selected filters.', 9.0, false, [0.45, 0.50, 0.56], 'C', $w);
        $pdf->setY($ry + 26.0);
    } else {
        foreach ($rows as $idx => $r) {
            $rowH = 18.0;
            if ($pdf->remainingHeight() < ($rowH + 26.0)) {
                $pdf->addPage();
                $drawHeader();
            }
            $ry = $pdf->getY();
            $bg = ($idx % 2 === 1) ? [0.975, 0.982, 0.992] : [1.0, 1.0, 1.0];
            $pdf->drawRect($left, $ry, $w, $rowH, $bg);
            $pdf->drawLine($left, $ry + $rowH, $left + $w, $ry + $rowH, [0.90, 0.92, 0.95], 0.4);

            $bal = (float)$r['current_balance'];
            $balPrefix = $bal > 0.005 ? 'Dr ' : ($bal < -0.005 ? 'Cr ' : '');
            $balStr = $balPrefix . number_format(abs($bal), 2);
            $balRgb = $bal > 0.005 ? [0.72, 0.11, 0.11] : ($bal < -0.005 ? [0.11, 0.31, 0.75] : [0.40, 0.44, 0.50]);

            $addrPhone = trim((string)($r['address'] ?? ''));
            if ($addrPhone === '' && !empty($r['phone'])) {
                $addrPhone = (string)$r['phone'];
            }

            $cx = $left;
            $pdf->drawText($cx + 2, $ry + 12.2, (string)($idx + 1), 7.8, false, [0.45, 0.49, 0.55], 'C', $cols[0]['w'] - 4);
            $cx += $cols[0]['w'];
            $pdf->drawText($cx + 4, $ry + 12.2, (string)$r['shop_name'], 8.0, true, [0.08, 0.12, 0.18], 'L', $cols[1]['w'] - 8);
            $cx += $cols[1]['w'];
            $pdf->drawText($cx + 4, $ry + 12.2, (string)($r['booker_name'] ?: '-'), 7.6, false, [0.30, 0.35, 0.42], 'L', $cols[2]['w'] - 8);
            $cx += $cols[2]['w'];
            $pdf->drawText($cx + 4, $ry + 12.2, (string)($r['area_name'] ?: '-'), 7.6, false, [0.20, 0.25, 0.32], 'L', $cols[3]['w'] - 8);
            $cx += $cols[3]['w'];
            $pdf->drawText($cx + 4, $ry + 12.2, $addrPhone !== '' ? $addrPhone : '-', 7.5, false, [0.35, 0.40, 0.47], 'L', $cols[4]['w'] - 8);
            $cx += $cols[4]['w'];
            $pdf->drawText($cx + 4, $ry + 12.2, $balStr, 8.2, true, $balRgb, 'R', $cols[5]['w'] - 8);

            $pdf->setY($ry + $rowH);
        }

        // Totals footer bar
        if ($pdf->remainingHeight() < 24.0) {
            $pdf->addPage();
        }
        $ty = $pdf->getY();
        $pdf->drawRect($left, $ty, $w, 22.0, [0.91, 0.94, 0.98], [0.72, 0.78, 0.86], 0.6);
        $labelW = $cols[0]['w'] + $cols[1]['w'] + $cols[2]['w'] + $cols[3]['w'] + $cols[4]['w'];
        $pdf->drawText($left + 6, $ty + 14.2, 'TOTAL OUTSTANDING BALANCE (' . count($rows) . ' Parties):', 8.5, true, [0.08, 0.14, 0.22], 'R', $labelW - 12);
        $netPrefix = $totalNet > 0.005 ? 'Dr ' : ($totalNet < -0.005 ? 'Cr ' : '');
        $pdf->drawText($left + $labelW + 4, $ty + 14.2, $netPrefix . number_format(abs($totalNet), 2), 9.0, true, $totalNet >= 0 ? [0.72, 0.11, 0.11] : [0.11, 0.31, 0.75], 'R', $cols[5]['w'] - 8);
        $pdf->setY($ty + 22.0);
    }

    $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $bookerLabel);
    $slug = trim((string)$slug, '_') ?: 'All_Bookers';

    return [
        'filename' => "Market_Credit_{$slug}_" . date('Y-m-d') . ".pdf",
        'title'    => "Parties Credit Report - {$bookerLabel}",
        'count'    => count($rows),
        'bytes'    => $pdf->output(),
    ];
}

/**
 * Build PDF bytes & metadata for a single customer's itemized Khata / Account Statement.
 * Enforces `can_user_access_customer($customerId)`.
 *
 * @return array{filename:string, title:string, count:int, bytes:string}
 */
function build_customer_ledger_pdf(int $customerId, ?string $rawFrom = null, ?string $rawTo = null): array
{
    if ($customerId <= 0) {
        throw new RuntimeException('Customer ID is required.');
    }
    if (function_exists('can_user_access_customer') && !can_user_access_customer($customerId)) {
        throw new RuntimeException('Access denied: This customer is outside your linked Order Booker.');
    }

    $cust = db_fetch_one("
        SELECT c.*, a.area_name, b.booker_name
        FROM customers c
        LEFT JOIN areas a ON a.id = c.area_id
        LEFT JOIN bookers b ON b.id = c.booker_id
        WHERE c.id = ? AND c.is_deleted = 0
    ", [$customerId]);
    if (!$cust) {
        throw new RuntimeException('Customer not found.');
    }

    [$fromDate, $toDate] = resolve_customer_ledger_date_range($customerId, $rawFrom, $rawTo);
    $liveBalance = recalculate_customer_balance($customerId);
    $ledgerData  = get_customer_ledger_statement($customerId, $fromDate, $toDate);
    $openingBal  = (float)($ledgerData['opening_balance'] ?? 0);
    $entries     = $ledgerData['entries'] ?? [];

    $periodDebit = 0.0;
    $periodCredit = 0.0;
    foreach ($entries as $e) {
        $periodDebit  += (float)($e['debit'] ?? 0);
        $periodCredit += (float)($e['credit'] ?? 0);
    }
    $closingBal = $openingBal + ($periodDebit - $periodCredit);

    $company = get_setting('distributor_name', defined('CLIENT_NAME') ? CLIENT_NAME : 'DMS');
    $pdf = new DmsSimplePdf(DmsSimplePdf::cleanText($company) . '  |  Customer Account Statement');

    dms_pdf_draw_company_banner(
        $pdf,
        'CUSTOMER LEDGER STATEMENT',
        format_date($fromDate) . ' to ' . format_date($toDate)
    );

    // Party info panel
    $left = $pdf->marginLeft();
    $w    = $pdf->contentWidth();
    $py   = $pdf->getY();
    $pdf->drawRect($left, $py, $w, 42.0, [0.96, 0.975, 0.995], [0.82, 0.86, 0.92], 0.6);

    $pdf->drawText($left + 10, $py + 15, (string)$cust['shop_name'], 11.0, true, [0.06, 0.12, 0.22], 'L', 330.0);
    $meta1 = implode('  |  ', array_filter([
        !empty($cust['customer_code']) ? 'Code: ' . $cust['customer_code'] : '',
        !empty($cust['area_name']) ? 'Area: ' . $cust['area_name'] : '',
        !empty($cust['booker_name']) ? 'Booker: ' . $cust['booker_name'] : '',
    ]));
    $pdf->drawText($left + 10, $py + 26.5, $meta1, 7.8, false, [0.30, 0.36, 0.44], 'L', 340.0);
    $meta2 = implode('  |  ', array_filter([
        !empty($cust['address']) ? (string)$cust['address'] : '',
        !empty($cust['phone']) ? 'Tel: ' . $cust['phone'] : '',
    ]));
    $pdf->drawText($left + 10, $py + 36.5, $meta2, 7.5, false, [0.38, 0.44, 0.52], 'L', 340.0);

    $livePrefix = $liveBalance > 0.005 ? 'Receivable (Dr)' : ($liveBalance < -0.005 ? 'Advance (Cr)' : 'Settled');
    $liveRgb = $liveBalance > 0.005 ? [0.72, 0.11, 0.11] : ($liveBalance < -0.005 ? [0.11, 0.31, 0.75] : [0.10, 0.50, 0.25]);
    $pdf->drawText($left + $w - 185, $py + 13, 'Current Live Balance (' . $livePrefix . ')', 7.5, false, [0.38, 0.44, 0.52], 'R', 175.0);
    $pdf->drawText($left + $w - 185, $py + 28, format_currency($liveBalance), 12.5, true, $liveRgb, 'R', 175.0);
    $pdf->drawText($left + $w - 185, $py + 38, 'Credit Limit: ' . format_currency((float)($cust['credit_limit'] ?? 0)), 7.2, false, [0.42, 0.47, 0.55], 'R', 175.0);
    $pdf->setY($py + 49.0);

    dms_pdf_draw_kpi_strip($pdf, [
        ['label' => 'Opening Balance (' . format_date($fromDate) . ')', 'value' => format_currency($openingBal)],
        ['label' => 'Total Billed / Debits (Dr)', 'value' => format_currency($periodDebit), 'rgb' => [0.72, 0.11, 0.11]],
        ['label' => 'Total Paid / Returns (Cr)', 'value' => format_currency($periodCredit), 'rgb' => [0.09, 0.48, 0.22]],
        ['label' => 'Closing Balance (' . format_date($toDate) . ')', 'value' => format_currency($closingBal), 'rgb' => $closingBal >= 0 ? [0.72, 0.11, 0.11] : [0.11, 0.31, 0.75]],
    ]);

    // Columns sum = 539.28 pt
    $cols = [
        ['title' => 'Date',           'w' => 58.0,  'align' => 'L'],
        ['title' => 'Voucher #',      'w' => 84.0,  'align' => 'L'],
        ['title' => 'Particulars / Description', 'w' => 193.28, 'align' => 'L'],
        ['title' => 'Debit (Dr)',     'w' => 66.0,  'align' => 'R'],
        ['title' => 'Credit (Cr)',    'w' => 66.0,  'align' => 'R'],
        ['title' => 'Balance',        'w' => 72.0,  'align' => 'R'],
    ];

    $drawHeader = static function () use ($pdf, $left, $w, $cols): void {
        $hy = $pdf->getY();
        $pdf->drawRect($left, $hy, $w, 20.0, [0.18, 0.24, 0.33]);
        $cx = $left;
        foreach ($cols as $col) {
            $pdf->drawText($cx + 4, $hy + 13.0, $col['title'], 8.0, true, [1, 1, 1], $col['align'], $col['w'] - 8.0);
            $cx += $col['w'];
        }
        $pdf->setY($hy + 20.0);
    };

    $drawHeader();

    // Opening Balance Row
    $oy = $pdf->getY();
    $pdf->drawRect($left, $oy, $w, 18.0, [0.95, 0.96, 0.98]);
    $pdf->drawLine($left, $oy + 18.0, $left + $w, $oy + 18.0, [0.85, 0.88, 0.92], 0.5);
    $cx = $left;
    $pdf->drawText($cx + 4, $oy + 12.0, format_date($fromDate), 7.8, false, [0.30, 0.35, 0.42], 'L', $cols[0]['w'] - 8);
    $cx += $cols[0]['w'];
    $pdf->drawText($cx + 4, $oy + 12.0, 'OPENING', 7.8, true, [0.30, 0.35, 0.42], 'L', $cols[1]['w'] - 8);
    $cx += $cols[1]['w'];
    $pdf->drawText($cx + 4, $oy + 12.0, 'Opening balance brought forward', 7.8, false, [0.30, 0.35, 0.42], 'L', $cols[2]['w'] - 8);
    $cx += $cols[2]['w'];
    $pdf->drawText($cx + 4, $oy + 12.0, '-', 7.8, false, [0.5, 0.5, 0.5], 'R', $cols[3]['w'] - 8);
    $cx += $cols[3]['w'];
    $pdf->drawText($cx + 4, $oy + 12.0, '-', 7.8, false, [0.5, 0.5, 0.5], 'R', $cols[4]['w'] - 8);
    $cx += $cols[4]['w'];
    $pdf->drawText($cx + 4, $oy + 12.0, number_format($openingBal, 2), 8.0, true, [0.15, 0.20, 0.28], 'R', $cols[5]['w'] - 8);
    $pdf->setY($oy + 18.0);

    $runningBal = $openingBal;
    if (empty($entries)) {
        $ey = $pdf->getY();
        $pdf->drawRect($left, $ey, $w, 24.0, [1, 1, 1], [0.88, 0.90, 0.94], 0.5);
        $pdf->drawText($left, $ey + 15.0, 'No ledger transactions recorded in this period.', 8.5, false, [0.45, 0.50, 0.56], 'C', $w);
        $pdf->setY($ey + 24.0);
    } else {
        foreach ($entries as $idx => $e) {
            $dr = (float)($e['debit'] ?? 0);
            $cr = (float)($e['credit'] ?? 0);
            $runningBal += ($dr - $cr);

            $descLines = DmsSimplePdf::wrapText((string)($e['description'] ?? ''), $cols[2]['w'] - 8.0, 7.6, false, 3);
            $lineH = 10.5;
            $rowH  = max(18.0, 7.5 + (count($descLines) * $lineH));

            if ($pdf->remainingHeight() < ($rowH + 26.0)) {
                $pdf->addPage();
                $drawHeader();
            }

            $ry = $pdf->getY();
            $bg = ($idx % 2 === 1) ? [0.975, 0.982, 0.992] : [1.0, 1.0, 1.0];
            $pdf->drawRect($left, $ry, $w, $rowH, $bg);
            $pdf->drawLine($left, $ry + $rowH, $left + $w, $ry + $rowH, [0.90, 0.92, 0.95], 0.4);

            $cx = $left;
            $pdf->drawText($cx + 4, $ry + 12.0, format_date((string)($e['entry_date'] ?? '')), 7.7, false, [0.20, 0.25, 0.32], 'L', $cols[0]['w'] - 8);
            $cx += $cols[0]['w'];
            $pdf->drawText($cx + 4, $ry + 12.0, (string)($e['entry_number'] ?: strtoupper((string)($e['reference_type'] ?? 'JV'))), 7.7, true, [0.08, 0.14, 0.22], 'L', $cols[1]['w'] - 8);
            $cx += $cols[1]['w'];
            foreach ($descLines as $li => $dLine) {
                $pdf->drawText($cx + 4, $ry + 11.5 + ($li * $lineH), $dLine, 7.6, false, [0.22, 0.27, 0.34], 'L', $cols[2]['w'] - 8);
            }
            $cx += $cols[2]['w'];
            $pdf->drawText($cx + 4, $ry + 12.0, $dr > 0 ? number_format($dr, 2) : '-', 7.9, $dr > 0, $dr > 0 ? [0.72, 0.11, 0.11] : [0.55, 0.58, 0.62], 'R', $cols[3]['w'] - 8);
            $cx += $cols[3]['w'];
            $pdf->drawText($cx + 4, $ry + 12.0, $cr > 0 ? number_format($cr, 2) : '-', 7.9, $cr > 0, $cr > 0 ? [0.09, 0.48, 0.22] : [0.55, 0.58, 0.62], 'R', $cols[4]['w'] - 8);
            $cx += $cols[4]['w'];
            $rbRgb = $runningBal > 0.005 ? [0.72, 0.11, 0.11] : ($runningBal < -0.005 ? [0.11, 0.31, 0.75] : [0.20, 0.45, 0.22]);
            $pdf->drawText($cx + 4, $ry + 12.0, number_format($runningBal, 2), 8.0, true, $rbRgb, 'R', $cols[5]['w'] - 8);

            $pdf->setY($ry + $rowH);
        }
    }

    // Period Totals Bar
    if ($pdf->remainingHeight() < 24.0) {
        $pdf->addPage();
    }
    $ty = $pdf->getY();
    $pdf->drawRect($left, $ty, $w, 22.0, [0.91, 0.94, 0.98], [0.72, 0.78, 0.86], 0.6);
    $labelW = $cols[0]['w'] + $cols[1]['w'] + $cols[2]['w'];
    $cx = $left;
    $pdf->drawText($cx + 4, $ty + 14.2, 'PERIOD TOTALS:', 8.3, true, [0.08, 0.14, 0.22], 'R', $labelW - 10);
    $cx += $labelW;
    $pdf->drawText($cx + 4, $ty + 14.2, number_format($periodDebit, 2), 8.4, true, [0.72, 0.11, 0.11], 'R', $cols[3]['w'] - 8);
    $cx += $cols[3]['w'];
    $pdf->drawText($cx + 4, $ty + 14.2, number_format($periodCredit, 2), 8.4, true, [0.09, 0.48, 0.22], 'R', $cols[4]['w'] - 8);
    $cx += $cols[4]['w'];
    $pdf->drawText($cx + 4, $ty + 14.2, number_format($closingBal, 2), 8.6, true, $closingBal >= 0 ? [0.72, 0.11, 0.11] : [0.11, 0.31, 0.75], 'R', $cols[5]['w'] - 8);
    $pdf->setY($ty + 22.0);

    $shopSlug = preg_replace('/[^a-zA-Z0-9_-]+/', '_', (string)$cust['shop_name']);
    $shopSlug = trim((string)$shopSlug, '_') ?: ('Customer_' . $customerId);

    return [
        'filename' => "Ledger_{$shopSlug}_" . date('Y-m-d') . ".pdf",
        'title'    => "Account Statement - {$cust['shop_name']}",
        'count'    => count($entries),
        'bytes'    => $pdf->output(),
    ];
}
