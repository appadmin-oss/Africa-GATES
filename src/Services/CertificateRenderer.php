<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\Pdf;
use AfricaGates\Support\Qr;
use AfricaGates\Support\SiteUrl;
use AfricaGates\Support\TrueType;
use Illuminate\Support\Carbon;

/**
 * The certificate as a PDF: A4 landscape, a white centre column framed by two panels of
 * geometric tiles, in two close shades per tier with an accent that matches the seal.
 *
 * ── DRAWN WITH Support\Pdf, NOT A LIBRARY ────────────────────────────────────
 *
 * Production has no shell and `vendor/` is never uploaded, so a new package is a page that
 * works here and fails there. Everything below is vector (panels, seal, QR, type), so it
 * prints sharp at A3; only the logo and an uploaded signature are pictures.
 *
 * Positions are the design's own, in its 1123 × 794 px sheet (A4 at 96 dpi), converted once
 * in {@see mm()}: the numbers here can be laid against the approved design one for one.
 */
final class CertificateRenderer
{
    private const W = 1123.0;
    private const H = 794.0;
    private const PANEL = 168.0;         // three tiles
    private const TILE  = 56.0;

    private const INK   = [16, 41, 44];
    private const MUTE  = [74, 82, 86];
    private const GREEN = [35, 123, 34];
    private const RED   = [156, 42, 34];
    private const RULE  = [229, 231, 231];
    private const WHITE = [255, 255, 255];

    /** Wording and colours per tier. pattern = [base, tone, accent]. */
    private const TIERS = [
        'winner' => ['title' => 'Certificate of Award', 'sub' => 'of Award', 'label' => 'Winner', 'seal' => 'WINNER',
            'colour' => [243, 180, 22], 'pattern' => [[16, 41, 44], [27, 63, 61], [243, 180, 22]]],
        'runner_up' => ['title' => 'Certificate of Distinction', 'sub' => 'of Distinction', 'label' => 'Runner-up', 'seal' => 'RUNNER-UP',
            'colour' => [196, 208, 208], 'pattern' => [[47, 58, 61], [63, 76, 80], [196, 208, 208]]],
        'shortlisted' => ['title' => 'Certificate of Nomination', 'sub' => 'of Nomination', 'label' => 'Official nominee', 'seal' => 'NOMINEE',
            'colour' => [35, 123, 34], 'pattern' => [[31, 107, 34], [40, 128, 42], [185, 227, 181]]],
        'participation' => ['title' => 'Certificate of Participation', 'sub' => 'of Participation', 'label' => 'Community nomination', 'seal' => 'COMMUNITY',
            'colour' => [127, 200, 124], 'pattern' => [[238, 247, 237], [224, 240, 222], [185, 223, 182]]],
    ];

    /** Used until an administrator names the signatories. */
    public const DEFAULT_SIGNATORIES = [
        1 => ['name' => 'Babatunde Adeola', 'title' => 'Convener, Africa GATES'],
        2 => ['name' => '', 'title' => ''],
    ];

    /** Left out of the script signature: "Dr Babatunde Adeola" signs "B. Adeola". */
    private const HONORIFICS = ['mr', 'mrs', 'ms', 'miss', 'dr', 'prof', 'professor', 'engr', 'eng', 'chief', 'hon',
        'sir', 'dame', 'alhaji', 'alhaja', 'arc', 'barr', 'rev', 'pst', 'pastor', 'hrh', 'oba', 'otunba', 'mallam'];

    public function __construct(private readonly ?string $publicRoot = null) {}

    /** @return array{title:string, sub:string, label:string, seal:string, colour:array, pattern:array} */
    public static function tierMeta(string $tier): array
    {
        return self::TIERS[$tier] ?? self::TIERS['participation'];
    }

    // ══ Signatories ══════════════════════════════════════════════════════════

    /** @return list<array{slot:int, name:string, title:string, image:string, script:string}> */
    public static function signatories(): array
    {
        $out = [];
        foreach (self::DEFAULT_SIGNATORIES as $slot => $def) {
            $s = self::signatory($slot);
            if ($s['name'] === '') $s = $slot === 1 ? ['name' => $def['name'], 'title' => $s['title'] ?: $def['title']] + $s : $s;
            if ($s['name'] !== '') $out[] = ['slot' => $slot] + $s + ['script' => self::scriptName($s['name'])];
        }
        return $out;
    }

    /** What is stored for one slot, blank where nothing is. @return array{name:string, title:string, image:string} */
    public static function signatory(int $slot): array
    {
        $out = ['name' => '', 'title' => '', 'image' => ''];
        try {
            $rows = \Illuminate\Database\Capsule\Manager::table('gates_settings')
                ->whereIn('key_name', array_map(static fn ($f) => "certificate_sig{$slot}_{$f}", array_keys($out)))->pluck('value', 'key_name');
            foreach ($out as $f => $_) $out[$f] = trim((string) ($rows["certificate_sig{$slot}_{$f}"] ?? ''));
        } catch (\Throwable) {
            // No settings table: the defaults print.
        }
        return $out;
    }

    /** First initial and surname, honorifics and post-nominals dropped. One name is used as it is. */
    public static function scriptName(string $name): string
    {
        $name  = trim((string) preg_replace('/\s*,.*$/u', '', $name));
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while (count($words) > 1 && in_array(mb_strtolower(rtrim($words[0], '.')), self::HONORIFICS, true)) array_shift($words);
        return count($words) <= 1 ? ($words[0] ?? '') : mb_strtoupper(mb_substr($words[0], 0, 1)) . '. ' . end($words);
    }

    // ══ The page ═════════════════════════════════════════════════════════════

    public function pdf(object $c, string $site = ''): string
    {
        $site = rtrim($site !== '' ? $site : SiteUrl::base(), '/');
        $tier = (string) $c->tier;
        $meta = self::tierMeta($tier);
        $sample = (int) ($c->id ?? 0) === 0;
        $pdf  = new Pdf(297.0, 210.0);
        $dir  = dirname(__DIR__, 2) . '/resources/fonts/';
        // The full-coverage face first: whatever DM Sans cannot spell is set from it.
        $pdf->font('text', $dir . 'AGText-Regular.ttf');
        $pdf->font('textb', $dir . 'AGText-Bold.ttf');
        $pdf->font('sans', $dir . 'DMSans-Regular.ttf', 'text');
        $pdf->font('bold', $dir . 'DMSans-Bold.ttf', 'textb');
        $pdf->font('mono', $dir . 'AGMono-Bold.ttf');
        $pdf->font('script', $dir . 'MrsSaintDelafield-Regular.ttf', 'text');

        $pdf->rect(0, 0, 297, 210, self::WHITE);
        $this->panel($pdf, 0.0, $meta['pattern'], self::seed($tier, 'L'), $tier === 'participation');
        $this->panel($pdf, self::W - self::PANEL, $meta['pattern'], self::seed($tier, 'R'), $tier === 'participation');

        $mid = self::W / 2;
        $this->picture($pdf, dirname(__DIR__, 2) . '/resources/certificates/logo.png', $mid - 17, 54, 34, 40);
        $this->centre($pdf, 'AFRICA GATES', $mid, 104, 16, 13, 'bold', self::INK, 4);
        $edition = trim($c->programme_title . ' · ' . $c->edition, ' ·');
        $this->fit($pdf, $edition, $mid, 124, 13, 11, 'sans', self::MUTE, 620);
        $this->centre($pdf, 'Certificate', $mid, 168, 84, 84, 'bold', self::INK, -3);
        $this->centre($pdf, $meta['sub'], $mid, 258, 26, 22, 'sans', self::GREEN);
        $this->centre($pdf, 'This certificate is proudly presented to', $mid, 312, 18, 14, 'sans', self::MUTE);

        $name = CertificateService::cleanName((string) $c->recipient_name);
        // A name is set in ONE face: a letter borrowed from another font is the one flaw its
        // owner would never stop seeing. Dots below are drawn, so this is rare; see undot().
        $face = self::spells($dir . 'DMSans-Bold.ttf', self::undot($name)[0]) ? 'bold' : 'textb';
        $this->fit($pdf, $name, $mid, 336, 52, 42, $face, self::INK, 640, $face === 'bold' ? -1 : 0);
        $this->box($pdf, $mid - 36, 398, 72, 3, $meta['colour']);

        $bottom = $this->sentence($pdf, $c, $mid);
        $this->paragraph($pdf, self::cite($c), $mid, $bottom + 8, 18, 12.5, 'sans', self::MUTE, 600, 2);

        $this->seal($pdf, $mid, 548 + 70, $meta, (string) $c->cycle_year);
        $this->foot($pdf, $c, $site, $mid);

        if ($sample || !empty($c->revoked_at)) {
            $flag = $sample ? 'SAMPLE, NOT VALID' : 'REVOKED';
            $w = self::wide($pdf, $flag, 'bold', 11, 1) + 24;
            $x = self::W - self::PANEL - 20 - $w;
            $this->box($pdf, $x, 24, $w, 26, $sample ? self::MUTE : self::RED);
            $this->centre($pdf, $flag, $x + $w / 2, 24, 26, 11, 'bold', self::WHITE, 1);
        }
        return $pdf->output();
    }

    /** The one sentence that says what this is. Returns where it ended. */
    private function sentence(Pdf $pdf, object $c, float $mid): float
    {
        $cat = (string) ($c->category_title ?? '');
        $of  = trim($c->programme_title . ', ' . $c->edition, ', ');
        $what = $cat !== '' ? $cat . ', ' . $of : $of;
        $line = match ((string) $c->tier) {
            'winner'      => 'is the Winner of ' . $what . '.',
            'runner_up'   => 'is the Runner-up for ' . $what . '.',
            'shortlisted' => 'was shortlisted as an Official Nominee for ' . $what . '.',
            default       => 'was nominated by the community for ' . $of . '.',
        };
        return $this->paragraph($pdf, $line, $mid, 416, 23, 16, 'sans', self::INK, 580, 3);
    }

    /** How it was decided, in the weights that decided it. */
    private static function cite(object $c): string
    {
        $pct = $c->community_pct ?? null;
        return match ((string) $c->tier) {
            'winner', 'runner_up' => $pct === null ? 'Decided by public vote and an independent judging panel.'
                : sprintf('Decided by public vote (%d%%) and an independent judging panel (%d%%).', $pct, 100 - (int) $pct),
            'shortlisted' => 'Named on the published shortlist for this award.',
            default => 'With thanks for the work that led others to put this name forward for recognition.',
        };
    }

    private function seal(Pdf $pdf, float $cx, float $cy, array $meta, string $year): void
    {
        $ops = [];
        for ($i = 0; $i < 80; $i++) {
            $a = M_PI * $i / 40;
            $r = $i % 2 === 0 ? 64 : 58;
            $ops[] = [$i === 0 ? 'M' : 'L', self::mm($cx + $r * sin($a)), self::mm($cy - $r * cos($a))];
        }
        $pdf->path($ops, $meta['colour']);
        $pdf->disc(self::mm($cx), self::mm($cy), self::mm(50), self::WHITE);
        $pdf->disc(self::mm($cx), self::mm($cy), self::mm(45.75), $meta['colour']);
        $pdf->disc(self::mm($cx), self::mm($cy), self::mm(44.25), self::WHITE);
        $this->centre($pdf, $meta['seal'], $cx, $cy - 24, 14, mb_strlen($meta['seal']) > 7 ? 9.5 : 12, 'bold', self::INK, 1.2);
        $this->centre($pdf, $year, $cx, $cy - 10, 26, 22, 'bold', self::INK);
        $this->centre($pdf, 'AFRICA GATES', $cx, $cy + 16, 10, 6.5, 'bold', self::MUTE, 1);
    }

    private function foot(Pdf $pdf, object $c, string $site, float $mid): void
    {
        $on    = Carbon::parse((string) $c->issued_at);
        $sigs  = array_slice(self::signatories(), 0, 2);
        $left  = self::PANEL + 64;
        $right = self::W - self::PANEL - 64 - 180;
        if (count($sigs) === 2) {
            $this->signature($pdf, $sigs[0], $left);
            $this->signature($pdf, $sigs[1], $right);
        } else {
            $this->centre($pdf, $on->format('j F Y'), $left + 90, 618, 16, 13, 'bold', self::INK);
            $this->underline($pdf, $left, 'Date of issue', '');
            $this->signature($pdf, $sigs[0], $right);
        }

        $this->box($pdf, self::PANEL + 64, 706, self::W - 2 * self::PANEL - 128, 1, self::RULE);
        $url  = $site . '/certificate/' . $c->code;
        $qr   = Qr::encodeBytes($url);
        $x    = $mid - 150;
        // The four-module quiet zone is inside the square, so the symbol is drawn a little larger.
        if ($qr !== null) $pdf->qr($qr, self::mm($x - 6), self::mm(710), self::mm(72));
        $x += 74;
        $this->put($pdf, 'Certificate number  ' . $c->code . (count($sigs) === 2 ? '   Issued ' . $on->format('j M Y') : ''), $x, 728, 14, 10, 'mono', self::INK);
        $this->put($pdf, 'Check it at ' . preg_replace('#^https?://#', '', $site) . '/certificate', $x, 746, 14, 10, 'sans', self::MUTE);
    }

    private function signature(Pdf $pdf, array $s, float $x): void
    {
        $file = $this->uploaded($s['image']);
        if ($file === null || !$this->picture($pdf, $file, $x + 5, 590, 170, 48)) {
            $this->fit($pdf, $s['script'], $x + 90, 590, 40, 34, 'script', self::INK, 176);
        }
        $this->underline($pdf, $x, $s['name'], $s['title']);
    }

    private function underline(Pdf $pdf, float $x, string $name, string $role): void
    {
        $this->box($pdf, $x, 642, 180, 1, self::INK);
        $this->fit($pdf, $name, $x + 90, 648, 15, 11, 'bold', self::INK, 180);
        if ($role !== '') $this->fit($pdf, $role, $x + 90, 663, 13, 9.5, 'sans', self::MUTE, 180);
    }

    // ══ The side panels ══════════════════════════════════════════════════════

    private static function seed(string $tier, string $side): int
    {
        return crc32($tier . $side) & 0x7fffffff;
    }

    /** Two close shades, with the accent on about one tile in seven so the panel stays calm. */
    private function panel(Pdf $pdf, float $left, array $pattern, int $seed, bool $sparse): void
    {
        [$base, $tone, $accent] = $pattern;
        $S = self::TILE;
        $kinds = array_merge(array_fill(0, 5, 'quarter'), array_fill(0, 4, 'half'), ['tri', 'dot', 'ring'], array_fill(0, $sparse ? 4 : 3, 'none'));
        // Its own generator: seeding the process-wide one would make the next random number
        // anywhere in this request predictable.
        $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $this->clip($pdf, $left, self::PANEL);
        $this->box($pdf, $left, 0, self::PANEL, self::H, $base);
        for ($row = 0; $row * $S < self::H; $row++) {
            for ($col = 0; $col < 3; $col++) {
                [$x, $y] = [$left + $col * $S, $row * $S];
                $bg = $rng->getInt(0, 99) < 65 ? $base : $tone;
                $fg = $rng->getInt(0, 99) < 14 ? $accent : ($bg === $base ? $tone : $base);
                $kind = $kinds[$rng->getInt(0, count($kinds) - 1)];
                $rot  = $rng->getInt(0, 3);
                // Half a pixel over on every side, or a viewer draws a hairline between tiles.
                $this->box($pdf, $x - 0.5, $y - 0.5, $S + 1, $S + 1, $bg);
                $this->tile($pdf, $kind, $rot, $x, $y, $fg, $bg);
            }
        }
        $pdf->popClip();
    }

    private function tile(Pdf $pdf, string $kind, int $rot, float $x, float $y, array $fg, array $bg): void
    {
        $S = self::TILE;
        $h = $S / 2;
        if ($kind === 'dot' || $kind === 'ring') {
            $pdf->disc(self::mm($x + $h), self::mm($y + $h), self::mm($kind === 'dot' ? $S * 0.3 : $S * 0.37), $fg);
            if ($kind === 'ring') $pdf->disc(self::mm($x + $h), self::mm($y + $h), self::mm($S * 0.23), $bg);
            return;
        }
        if ($kind === 'none') return;
        // One drawing of each shape, turned about the tile's centre.
        $k = 0.5522847;
        $ops = match ($kind) {
            'quarter' => [['M', 0, 0], ['L', $S, 0], ['C', $S, $k * $S, $k * $S, $S, 0, $S]],
            'half'    => [['M', 0, 0], ['C', $k * $h, 0, $h, $h - $k * $h, $h, $h], ['C', $h, $h + $k * $h, $k * $h, $S, 0, $S]],
            default   => [['M', 0, 0], ['L', $S, 0], ['L', 0, $S]],
        };
        foreach ($ops as &$o) {
            for ($i = 1; $i + 1 < count($o); $i += 2) {
                [$u, $v] = [$o[$i], $o[$i + 1]];
                for ($t = 0; $t < $rot; $t++) [$u, $v] = [$S - $v, $u];
                [$o[$i], $o[$i + 1]] = [self::mm($x + $u), self::mm($y + $v)];
            }
        }
        unset($o);
        $pdf->path($ops, $fg);
    }

    // ══ Hands ════════════════════════════════════════════════════════════════

    private static function mm(float $px): float
    {
        return $px * 297.0 / self::W;
    }

    private function clip(Pdf $pdf, float $x, float $w): void
    {
        $pdf->pushClip(self::mm($x), 0, self::mm($w), 210.0);
    }

    private function box(Pdf $pdf, float $x, float $y, float $w, float $h, array $rgb): void
    {
        $pdf->rect(self::mm($x), self::mm($y), self::mm($w), self::mm($h), $rgb);
    }

    /** `$top` and `$line` are a CSS line box; the capitals sit in the middle of it. */
    private function put(Pdf $pdf, string $s, float $x, float $top, float $line, float $px, string $face, array $rgb, float $spacing = 0): void
    {
        [$s, $dots] = self::undot($s);
        $base = $top + $line / 2 + $px * 0.35;
        $pdf->text($s, self::mm($x), self::mm($base), $face, $px * 0.75, $rgb, $spacing / $px * 1000);
        foreach ($dots as $i) {
            $before = self::wide($pdf, mb_substr($s, 0, $i), $face, $px, $spacing);
            $letter = self::wide($pdf, mb_substr($s, $i, 1), $face, $px, $spacing) - $spacing;
            $r = $px * ($face === 'bold' || $face === 'textb' ? 0.072 : 0.055);
            $pdf->disc(self::mm($x + $before + $letter / 2), self::mm($base + $px * 0.17), self::mm($r), $rgb);
        }
    }

    /**
     * Take the dots below out of a string, and say which letters they belong under.
     *
     * The house face has no ọ, ẹ, ṣ, ị or ụ, and no font bundled here has every one of them
     * WITH a tone mark: "Adébáyọ̀" lost its last accent silently. But ọ̀ is ò with a dot, and
     * the face has ò. So the letter is set as the face draws it and the dot is drawn beneath.
     *
     * @return array{0:string, 1:list<int>} the string, and the character positions
     */
    private static function undot(string $s): array
    {
        if (!class_exists(\Normalizer::class)) return [$s, []];
        $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
        $out = ''; $dots = [];
        foreach (preg_split('/(?=\P{M})/u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $letter) {
            $plain = str_replace("\u{0323}", '', $letter);
            if ($plain !== $letter) $dots[] = mb_strlen($out);
            $out .= \Normalizer::normalize($plain, \Normalizer::FORM_C) ?: $plain;
        }
        return [$out, $dots];
    }

    /** Width in px, spacing after every letter included. */
    private static function wide(Pdf $pdf, string $s, string $face, float $px, float $spacing = 0): float
    {
        return $pdf->width(self::undot($s)[0], $face, $px * 0.75, $spacing / $px * 1000) / self::mm(1);
    }

    private function centre(Pdf $pdf, string $s, float $cx, float $top, float $line, float $px, string $face, array $rgb, float $spacing = 0): void
    {
        $w = self::wide($pdf, $s, $face, $px, $spacing) - $spacing;
        $this->put($pdf, $s, $cx - $w / 2, $top, $line, $px, $face, $rgb, $spacing);
    }

    /** Centred, and made smaller until it fits: a long name is set small, never cut. */
    private function fit(Pdf $pdf, string $s, float $cx, float $top, float $line, float $px, string $face, array $rgb, float $max, float $spacing = 0): void
    {
        $w = self::wide($pdf, $s, $face, $px, $spacing);
        if ($w > $max) $px *= $max / $w;
        $this->centre($pdf, $s, $cx, $top, $line, $px, $face, $rgb, $spacing);
    }

    /** Centred lines, shrunk until they fit in `$most`. Returns the bottom edge. */
    private function paragraph(Pdf $pdf, string $s, float $cx, float $top, float $line, float $px, string $face, array $rgb, float $max, int $most): float
    {
        do {
            $lines = [''];
            foreach (preg_split('/\s+/u', trim($s)) ?: [] as $word) {
                $try = trim(end($lines) . ' ' . $word);
                if (end($lines) !== '' && self::wide($pdf, $try, $face, $px) > $max) $lines[] = $word;
                else $lines[count($lines) - 1] = $try;
            }
            $fits = count($lines) <= $most;
            if (!$fits) { $px *= 0.94; $line *= 0.94; }
        } while (!$fits && $px > 6);
        foreach ($lines as $i => $l) $this->centre($pdf, $l, $cx, $top + $i * $line, $line, $px, $face, $rgb);
        return $top + count($lines) * $line;
    }

    private static function spells(string $font, string $s): bool
    {
        $f = TrueType::load($font);
        if (!$f) return false;
        foreach (mb_str_split($s) as $ch) if ($ch !== ' ' && $f->gid(mb_ord($ch)) === 0) return false;
        return true;
    }

    /** A PNG or JPEG drawn whole inside a box, flattened on white (the PDF takes no alpha). */
    private function picture(Pdf $pdf, string $file, float $x, float $y, float $w, float $h): bool
    {
        $src = is_file($file) ? @imagecreatefromstring((string) file_get_contents($file)) : false;
        if ($src === false) return false;
        [$iw, $ih] = [imagesx($src), imagesy($src)];
        $flat = imagecreatetruecolor($iw, $ih);
        // Filled past the edges; GD's rectangle includes both corners.
        imagefilledrectangle($flat, 0, 0, $iw, $ih, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $src, 0, 0, 0, 0, $iw, $ih);
        ob_start();
        imagejpeg($flat, null, 94);
        $jpeg = (string) ob_get_clean();
        $k = min($w / $iw, $h / $ih);
        [$dw, $dh] = [$iw * $k, $ih * $k];
        return $pdf->image($jpeg, self::mm($x + ($w - $dw) / 2), self::mm($y + ($h - $dh) / 2), self::mm($dw), self::mm($dh), 0.5);
    }

    /** An uploaded signature, from public/uploads and nowhere else a settings row might name. */
    private function uploaded(string $path): ?string
    {
        if ($path === '') return null;
        $public  = $this->publicRoot ?? dirname(__DIR__, 2) . '/public';
        $uploads = realpath($public . '/uploads');
        $file    = realpath($public . '/' . ltrim($path, '/'));
        return $uploads && $file && str_starts_with($file, $uploads . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
    }

    // ══ Files ════════════════════════════════════════════════════════════════

    /** @param iterable<object> $certs @return string a temporary file the caller sends and deletes */
    public function zip(iterable $certs, string $site = ''): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'agcert');
        $zip  = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('The ZIP could not be created.');
        foreach ($certs as $c) $zip->addFromString(self::fileName($c), $this->pdf($c, $site));
        $zip->close();
        return $path;
    }

    public static function fileName(object $c): string
    {
        return sprintf('%s-%s-%s.pdf', $c->code, str_replace('_', '-', (string) $c->tier),
            \AfricaGates\Support\Slug::make((string) $c->recipient_name, 60) ?: 'certificate');
    }

    /** What a tier looks like. Never stored, and it says so on its face. */
    public static function sample(string $tier): object
    {
        $tier = isset(self::TIERS[$tier]) ? $tier : 'shortlisted';
        return (object) ['id' => 0, 'code' => 'AG-' . date('Y') . '-SMPL-PRVW', 'tier' => $tier, 'recipient_name' => 'Ngozi Adébáyọ̀ Okonkwo',
            'category_title' => $tier === 'participation' ? null : 'Volunteer Service Award', 'programme_title' => 'Africa GATES Awards',
            'edition' => date('Y'), 'cycle_year' => (int) date('Y'), 'community_pct' => (int) round((new RuleEngine())->weights()['community'] * 100),
            'issued_at' => Carbon::now()->toDateTimeString(), 'revoked_at' => null];
    }
}
