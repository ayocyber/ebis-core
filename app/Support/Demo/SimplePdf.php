<?php

namespace App\Support\Demo;

/**
 * A plain text PDF with headings and wrapped paragraphs, for the demo kit
 * (php artisan demo:kit). Real, selectable text, so the app and Claude read it
 * like any other PDF. Text is Windows-1252, so £, – and ’ print correctly.
 */
class SimplePdf
{
    private const WIDTH = 612;

    private const HEIGHT = 792;

    private const MARGIN = 64;

    /** @var list<list<array{font: string, size: float, text: string, gap: float}>> */
    private array $pages = [[]];

    private float $y = self::HEIGHT - self::MARGIN;

    public function title(string $text): self
    {
        return $this->block($text, 'F2', 16, 10, 8);
    }

    public function heading(string $text): self
    {
        return $this->block($text, 'F2', 12, 8, 6);
    }

    public function para(string $text): self
    {
        return $this->block($text, 'F1', 10.5, 6, 0);
    }

    /**
     * "Label: value" lines, one per entry.
     *
     * @param  array<string, string>  $rows
     */
    public function facts(array $rows): self
    {
        foreach ($rows as $label => $value) {
            $this->block("{$label}: {$value}", 'F1', 10.5, 1, 0);
        }

        return $this->space(6);
    }

    /** @param  list<string>  $items */
    public function bullets(array $items): self
    {
        foreach ($items as $item) {
            $this->block('•  '.$item, 'F1', 10.5, 2, 0);
        }

        return $this->space(5);
    }

    public function space(float $points): self
    {
        $this->y -= $points;

        return $this;
    }

    public function newPage(): self
    {
        $this->pages[] = [];
        $this->y = self::HEIGHT - self::MARGIN;

        return $this;
    }

    private function block(string $text, string $font, float $size, float $after, float $before): self
    {
        $this->y -= $before;
        // Helvetica averages about half the font size per character.
        $perLine = (int) floor((self::WIDTH - 2 * self::MARGIN) / ($size * 0.5));
        foreach (explode("\n", wordwrap($text, $perLine, "\n", true)) as $line) {
            if ($this->y < self::MARGIN + $size) {
                $this->newPage();
            }
            $this->y -= $size * 1.35;
            $this->pages[count($this->pages) - 1][] = ['font' => $font, 'size' => $size, 'text' => $line, 'gap' => $this->y];
        }
        $this->y -= $after;

        return $this;
    }

    public function render(): string
    {
        $fonts = '<< /F1 3 0 R /F2 4 0 R >>';
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $kids = [];
        $total = count($this->pages);
        foreach ($this->pages as $i => $lines) {
            $page = 5 + $i * 2;
            $kids[] = "{$page} 0 R";
            $ops = [];
            foreach ($lines as $l) {
                $ops[] = sprintf('BT /%s %.1f Tf %d %.1f Td (%s) Tj ET', $l['font'], $l['size'], self::MARGIN, $l['gap'], self::escape($l['text']));
            }
            $ops[] = sprintf('BT /F1 8 Tf %d 36 Td (%s) Tj ET', self::WIDTH - self::MARGIN - 50, self::escape('Page '.($i + 1).' of '.$total));
            $stream = implode("\n", $ops);
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] /Contents '.($page + 1)." 0 R /Resources << /Font {$fonts} >> >>";
            $objects[$page + 1] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $body) {
            $offsets[$n] = strlen($pdf);
            $pdf .= "{$n} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = count($objects) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    private static function escape(string $text): string
    {
        $cp1252 = (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $cp1252);
    }
}
