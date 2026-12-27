<?php

namespace App\Support;

class SimplePdf
{
    private const PAGE_WIDTH = 595.28;

    private const PAGE_HEIGHT = 841.89;

    private const CHAR_WIDTHS = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    private array $pages = [];

    private int $current = -1;

    private float $width;

    private float $height;

    private string $title;

    private string $creator;

    public function __construct(?float $width = null, ?float $height = null, string $title = 'Reporte', string $creator = 'MesaPacifico')
    {
        $this->width = $width ?? self::PAGE_WIDTH;
        $this->height = $height ?? self::PAGE_HEIGHT;
        $this->title = $title;
        $this->creator = $creator;
    }

    public function addPage(): void
    {
        $this->pages[] = [];
        $this->current = count($this->pages) - 1;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function usePage(int $index): void
    {
        if (! array_key_exists($index, $this->pages)) {
            throw new \OutOfBoundsException('Página PDF inexistente.');
        }

        $this->current = $index;
    }

    public function rect(float $x, float $top, float $width, float $height, ?string $fill = null, ?string $stroke = null, float $lineWidth = 0.5): void
    {
        $pdfY = $this->height - $top - $height;
        $command = '';

        if ($fill !== null) {
            $command .= $this->color($fill, true)."\n";
        }

        if ($stroke !== null) {
            $command .= $this->color($stroke, false)."\n".sprintf('%.2F w', $lineWidth)."\n";
        }

        $command .= sprintf('%.2F %.2F %.2F %.2F re', $x, $pdfY, $width, $height).($fill !== null && $stroke !== null ? ' B' : ($fill !== null ? ' f' : ' S'));

        $this->addCommand($command);
    }

    public function line(float $x1, float $top1, float $x2, float $top2, string $color = '#24332f', float $lineWidth = 0.5): void
    {
        $this->addCommand(
            $this->color($color, false)."\n"
            .sprintf('%.2F w', $lineWidth)."\n"
            .sprintf('%.2F %.2F m %.2F %.2F l S', $x1, $this->height - $top1, $x2, $this->height - $top2)
        );
    }

    public function circle(float $centerX, float $centerTop, float $radius, string $fill): void
    {
        $c = $radius * 0.5522847498;
        $x = $centerX;
        $y = $this->height - $centerTop;
        $r = $radius;

        $path = sprintf('%.2F %.2F m', $x + $r, $y)."\n"
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x + $r, $y + $c, $x + $c, $y + $r, $x, $y + $r)."\n"
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x - $c, $y + $r, $x - $r, $y + $c, $x - $r, $y)."\n"
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x - $r, $y - $c, $x - $c, $y - $r, $x, $y - $r)."\n"
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x + $c, $y - $r, $x + $r, $y - $c, $x + $r, $y)."\n"
            .'f';

        $this->addCommand($this->color($fill, true)."\n".$path);
    }

    public function text(string $text, float $x, float $top, float $size = 10, string $color = '#f7f1e7', bool $bold = false, string $align = 'left'): float
    {
        $text = trim(preg_replace('/\s+/u', ' ', str_replace(["\r", "\n"], ' ', $text)) ?? $text);
        $width = $this->stringWidth($text, $size, $bold);
        $drawX = match ($align) {
            'center' => $x - ($width / 2),
            'right' => $x - $width,
            default => $x,
        };
        $baseline = $this->height - ($top + $size * 0.8);
        $encoded = $this->encode($text);

        $this->addCommand(
            $this->color($color, true)."\n"
            .'BT /'.($bold ? 'F2' : 'F1').' '.sprintf('%.2F', $size).' Tf '
            .sprintf('%.2F %.2F Td', $drawX, $baseline)
            .' ('.$this->escape($encoded).') Tj ET'
        );

        return $width;
    }

    public function wrappedText(
        string $text,
        float $x,
        float $top,
        float $width,
        float $size = 10,
        string $color = '#f7f1e7',
        bool $bold = false,
        float $lineHeightFactor = 1.35,
        string $align = 'left',
    ): float {
        $lines = $this->wrapLines($text, $width, $size, $bold);
        $lineHeight = $size * $lineHeightFactor;
        $anchorX = match ($align) {
            'center' => $x + ($width / 2),
            'right' => $x + $width,
            default => $x,
        };

        foreach ($lines as $index => $line) {
            $this->text($line, $anchorX, $top + ($index * $lineHeight), $size, $color, $bold, $align);
        }

        return count($lines) * $lineHeight;
    }

    public function wrapLines(string $text, float $maxWidth, float $size, bool $bold = false): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        $paragraphs = explode("\n", $normalized);
        $lines = [];

        foreach ($paragraphs as $paragraph) {
            $paragraph = trim(preg_replace('/[ \t]+/u', ' ', $paragraph) ?? $paragraph);

            if ($paragraph === '') {
                continue;
            }

            $current = '';

            foreach (preg_split('/\s+/u', $paragraph) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }

                $candidate = $current === '' ? $word : $current.' '.$word;

                if ($this->stringWidth($candidate, $size, $bold) <= $maxWidth) {
                    $current = $candidate;

                    continue;
                }

                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }

                if ($this->stringWidth($word, $size, $bold) <= $maxWidth) {
                    $current = $word;

                    continue;
                }

                $chunk = '';

                foreach (mb_str_split($word) as $char) {
                    if ($chunk !== '' && $this->stringWidth($chunk.$char, $size, $bold) > $maxWidth) {
                        $lines[] = $chunk;
                        $chunk = $char;
                    } else {
                        $chunk .= $char;
                    }
                }

                $current = $chunk;
            }

            if ($current !== '') {
                $lines[] = $current;
            }
        }

        return $lines === [] ? [''] : $lines;
    }

    public function fitText(string $text, float $maxWidth, float $size, bool $bold = false): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if ($this->stringWidth($text, $size, $bold) <= $maxWidth) {
            return $text;
        }

        $suffix = '...';
        $length = mb_strlen($text);

        while ($length > 0) {
            $candidate = rtrim(mb_substr($text, 0, $length)).$suffix;

            if ($this->stringWidth($candidate, $size, $bold) <= $maxWidth) {
                return $candidate;
            }

            $length--;
        }

        return $suffix;
    }

    public function stringWidth(string $text, float $size, bool $bold = false): float
    {
        $encoded = $this->encode($text);
        $length = strlen($encoded);
        $units = 0.0;

        for ($i = 0; $i < $length; $i++) {
            $ord = ord($encoded[$i]);
            $units += self::CHAR_WIDTHS[$ord] ?? 556;
        }

        return $units * $size / 1000 * ($bold ? 1.05 : 1.0);
    }

    public function getWidth(): float
    {
        return $this->width;
    }

    public function getHeight(): float
    {
        return $this->height;
    }

    public function output(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }

        $pageIds = [];
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '';
        $objects[3] = '<< /Title ('.$this->escape($this->encode($this->title)).') /Producer ('.$this->escape($this->encode($this->creator)).') >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($this->pages as $index => $commands) {
            $pageId = 6 + ($index * 2);
            $contentId = $pageId + 1;
            $pageIds[] = $pageId.' 0 R';
            $stream = implode("\n", $commands);

            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.sprintf('%.2F %.2F', $this->width, $this->height).'] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageIds).'] /Count '.count($this->pages).' >>';
        $maxId = max(array_keys($objects));

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        for ($id = 1; $id <= $maxId; $id++) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$objects[$id]."\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".($maxId + 1)."\n0000000000 65535 f \n";

        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size ".($maxId + 1)." /Root 1 0 R /Info 3 0 R >>\nstartxref\n".$xrefOffset."\n%%EOF";

        return $pdf;
    }

    private function addCommand(string $command): void
    {
        if ($this->current < 0) {
            $this->addPage();
        }

        $this->pages[$this->current][] = $command;
    }

    private function color(string $hex, bool $fill): string
    {
        $hex = ltrim($hex, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;

        return sprintf('%.3F %.3F %.3F %s', $r, $g, $b, $fill ? 'rg' : 'RG');
    }

    private function encode(string $text): string
    {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);

        if ($encoded === false) {
            $encoded = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? $text;
        }

        return $encoded;
    }

    private function escape(string $value): string
    {
        $out = '';
        $length = strlen($value);

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            $ord = ord($char);

            if ($char === '\\' || $char === '(' || $char === ')') {
                $out .= '\\'.$char;
            } elseif ($ord < 32 || $ord > 126) {
                $out .= sprintf('\\%03o', $ord);
            } else {
                $out .= $char;
            }
        }

        return $out;
    }
}
