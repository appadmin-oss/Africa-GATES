<?php
declare(strict_types=1);

namespace AfricaGates\Services;

/**
 * THE CHAMPION'S CARD — what a champion shares, and what a WhatsApp preview of their page shows.
 *
 * Its own layout, not BackedCard's (23 Dec 2026): on that one the title sat on top of the name,
 * the honour was a grey lead line, and a champion with no photo was two letters in an empty box.
 * Here the title and the name are the picture: the person in a gold medallion inside a laurel,
 * their votes on the seal below it, and the words in one measured block that cannot collide.
 *
 * Read at about 350px wide in a chat, so nothing on it is smaller than 24px of 1200.
 * Drawn at twice the size and brought down, because GD draws its ellipses without
 * anti-aliasing and a medallion is all curves. Sizes below are PIXELS of the finished card.
 * GD from the bundled faces (FlierRaster); null where GD or a face is missing.
 */
final class ChampionCard
{
    use FlierRaster;

    public const W = 1200;
    public const H = 630;
    private const S = 2;

    /** @param array{name:?string, photo:string, title:string, kicker:string, line:string, seal:string, foot:string} $f */
    public function png(array $f): ?string
    {
        if (!function_exists('imagecreatetruecolor') || !FlierService::fontsPresent()['ok']) return null;
        $S = self::S;
        $im = imagecreatetruecolor(self::W * $S, self::H * $S);
        imagealphablending($im, true);
        $c = static function (string $hex, int $alpha = 0) use ($im): int { [$r, $g, $b] = FlierLayout::rgb($hex); return (int) imagecolorallocatealpha($im, $r, $g, $b, $alpha); };
        [$white, $gold, $mist, $muted] = [$c(FlierLayout::C_WHITE), $c(FlierLayout::C_GOLD), $c(FlierLayout::C_MIST), $c(FlierLayout::C_MUTED)];
        [$bold, $semi, $disp] = [FlierService::fontPath('bold'), FlierService::fontPath('semibold'), FlierService::fontPath('display')];

        $this->vGradient($im, 0, 0, self::W * $S, self::H * $S, FlierLayout::rgb(FlierLayout::C_BG_TOP), FlierLayout::rgb(FlierLayout::C_BG_BOTTOM));

        // ── The medallion: a soft light, the laurel, the ring, the person, the seal ─────
        [$cx, $cy, $r] = [934, 262, 136];
        for ($i = 30; $i > 0; $i--) $this->disc($im, $cx, $cy, 130 + $i * 7, $c(FlierLayout::C_MUTED, 126));
        $this->laurel($im, $cx, $cy, $r + 38, $gold);
        $this->disc($im, $cx, $cy, $r + 9, $gold);
        $this->disc($im, $cx, $cy, $r + 3, $c(FlierLayout::C_BG_BOTTOM));
        $this->disc($im, $cx, $cy, $r, $c(FlierLayout::C_PANEL));
        $src = $f['photo'] !== '' ? $this->loadPhoto($f['photo']) : null;
        if ($src) { $this->portrait($im, $src, $cx, $cy, $r); imagedestroy($src); }
        elseif ($f['name'] !== null) {
            $words = preg_split('/\s+/', trim($f['name'])) ?: [];
            $ini = mb_strtoupper(mb_substr($words[0] ?? '', 0, 1) . (count($words) > 1 ? mb_substr((string) end($words), 0, 1) : ''));
            $this->centred($im, $ini, 112, $disp, $gold, $cx, $cy);
        } else {
            $this->star($im, $cx, $cy, 78, $gold); // no name to take letters from: somebody who asked not to be shown
        }
        $sw = max(190.0, $this->w($f['seal'], 32, $bold) + 64);
        $this->pill($im, ($cx - $sw / 2 - 5) * $S, ($cy + $r - 29) * $S, ($sw + 10) * $S, 70 * $S, $c(FlierLayout::C_BG_BOTTOM));
        $this->pill($im, ($cx - $sw / 2) * $S, ($cy + $r - 24) * $S, $sw * $S, 60 * $S, $gold);
        $this->centred($im, $f['seal'], 32, $bold, $c(FlierLayout::C_ON_GOLD), $cx, $cy + $r + 6);

        // ── The words: measured first, then set as one block in the middle of their space ──
        [$x, $cw] = [76, 600];
        $name = $f['name'] ?? 'A proud supporter';
        [$size, $lines] = [52, []];
        foreach ([92, 82, 72, 62, 52] as $try) {
            $lines = $this->wrapMeasured($name, $cw * $S, $try * .75 * $S, $disp, 2);
            $size = $try;
            if ($lines !== [] && max(array_map(fn (string $l): float => $this->w($l, $try, $disp), $lines)) <= $cw && implode(' ', $lines) === trim((string) preg_replace('/\s+/', ' ', $name))) break;
        }
        // The host may name the title themselves, at any length: smaller first, then a second line.
        $titleSize = 42;
        while ($titleSize > 34 && $this->w($f['title'], $titleSize, $semi) > $cw) $titleSize -= 2;
        $titles = $this->wrapMeasured($f['title'], $cw * $S, $titleSize * .75 * $S, $semi, 2);
        $tstep = $titleSize * 1.2;
        $step = $size * 1.14;
        $block = $tstep * (count($titles) - 1) + $titleSize + 18 + $step * count($lines) + 26 + 30;
        $y = 296 - $block / 2 + $titleSize * .8;                      // a baseline, as every y below is
        if ($f['kicker'] !== '') $this->put($im, $this->trim($f['kicker'], 26, $semi, $cw), 26, $semi, $muted, $x, 92);
        foreach ($titles as $i => $l) $this->put($im, $this->trim($l, $titleSize, $semi, $cw), $titleSize, $semi, $gold, $x, $y + $i * $tstep);
        $y += (count($titles) - 1) * $tstep;
        $y += 18 + $titleSize * .2 + $size * .9;
        foreach ($lines as $l) { $this->put($im, $l, $size, $disp, $white, $x, $y); $y += $step; }
        $y += 26 + 30 * .8 - $size * .9;
        $this->put($im, $this->trim($f['line'], 30, $semi, $cw), 30, $semi, $mist, $x, $y);

        // ── The foot: which award, and whose ────────────────────────────────────────────
        imagefilledrectangle($im, $x * $S, 524 * $S, (self::W - $x) * $S - 1, 526 * $S - 1, $c(FlierLayout::C_GOLD, 80));
        $brand = 'Africa GATES'; $bw = $this->w($brand, 26, $bold);
        $this->put($im, $this->trim($f['foot'], 26, $semi, self::W - 2 * $x - $bw - 40), 26, $semi, $mist, $x, 576);
        $this->put($im, $brand, 26, $bold, $white, self::W - $x - $bw, 576);

        $out = imagecreatetruecolor(self::W, self::H);
        imagecopyresampled($out, $im, 0, 0, 0, 0, self::W, self::H, self::W * $S, self::H * $S);
        imagedestroy($im);
        ob_start();
        imagepng($out, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($out);
        return $png === '' ? null : $png;
    }

    // Type in finished pixels: imagettftext() wants points, and the canvas is drawn at S times.

    private function put($im, string $s, float $px, string $font, int $col, float $x, float $y): void
    {
        $this->text($im, $s, $px * .75 * self::S, $font, $col, $x * self::S, $y * self::S);
    }

    private function w(string $s, float $px, string $font): float
    {
        return $this->width($s, $px * .75 * self::S, $font) / self::S;
    }

    /** Centred on a point by its own ink, since a baseline is not a middle (FlierRaster). */
    private function centred($im, string $s, float $px, string $font, int $col, float $cx, float $cy): void
    {
        $b = imagettfbbox($px * .75 * self::S, 0, $font, $s);
        if ($b === false) return;
        $this->text($im, $s, $px * .75 * self::S, $font, $col, $cx * self::S - ($b[0] + $b[2]) / 2, $cy * self::S - ($b[1] + $b[7]) / 2);
    }

    private function trim(string $s, float $px, string $font, float $max): string
    {
        if ($this->w($s, $px, $font) <= $max) return $s;
        $n = mb_strlen($s);
        while ($n > 1 && $this->w(mb_substr($s, 0, $n) . '…', $px, $font) > $max) $n--;
        return rtrim(mb_substr($s, 0, $n)) . '…';
    }

    private function disc($im, float $cx, float $cy, float $r, int $col): void
    {
        imagefilledellipse($im, (int) round($cx * self::S), (int) round($cy * self::S), (int) round($r * 2 * self::S), (int) round($r * 2 * self::S), $col);
    }

    /** The photo as a circle: the square crop every other graphic makes, with its corners cleared. */
    private function portrait($im, $src, float $cx, float $cy, float $r): void
    {
        $d = (int) round($r * 2 * self::S);
        $sq = imagecreatetruecolor($d, $d);
        $this->cover($sq, $src, 0, 0, $d, $d);
        imagealphablending($sq, false);
        imagesavealpha($sq, true);
        $clear = imagecolorallocatealpha($sq, 0, 0, 0, 127);
        $h = $d / 2;
        for ($y = 0; $y < $d; $y++) {
            $in = (int) floor($h - sqrt(max(0.0, $h * $h - ($y + .5 - $h) ** 2)));
            if ($in > 0) { imageline($sq, 0, $y, $in - 1, $y, $clear); imageline($sq, $d - $in, $y, $d - 1, $y, $clear); }
        }
        imagecopy($im, $sq, (int) round(($cx - $r) * self::S), (int) round(($cy - $r) * self::S), 0, 0, $d, $d);
        imagedestroy($sq);
    }

    /** Two branches, open at the top; the same geometry as templates/partials/laurel.twig. */
    private function laurel($im, float $cx, float $cy, float $r, int $col): void
    {
        foreach ([1, -1] as $side) {
            for ($i = 0; $i < 9; $i++) {
                $a = deg2rad(48 - $i * 13);
                [$nx, $ny, $tx, $ty] = [cos($a), sin($a), sin($a), -cos($a)];
                $len = 50 - $i * 2.2;
                foreach ([[.52, 1.0], [-.44, .8]] as [$lean, $k]) {
                    $dx = $tx * cos($lean) + $nx * sin($lean); $dy = $ty * cos($lean) + $ny * sin($lean);
                    $pts = [];
                    for ($j = 0; $j <= 16; $j++) {
                        $t = $j <= 8 ? $j / 8 : (16 - $j) / 8;
                        $w = sin(M_PI * $t ** .85) * $len * $k * .23 * ($j <= 8 ? 1 : -1);
                        $px = $nx * $r + $dx * $len * $k * $t - $dy * $w;
                        $py = $ny * $r + $dy * $len * $k * $t + $dx * $w;
                        $pts[] = (int) round(($cx + $side * $px) * self::S); $pts[] = (int) round(($cy + $py) * self::S);
                    }
                    imagefilledpolygon($im, $pts, $col);
                }
            }
        }
    }

    private function star($im, float $cx, float $cy, float $r, int $col): void
    {
        $pts = [];
        for ($i = 0; $i < 10; $i++) {
            $a = deg2rad(-90 + $i * 36); $q = $i % 2 ? $r * .42 : $r;
            $pts[] = (int) round(($cx + cos($a) * $q) * self::S); $pts[] = (int) round(($cy + sin($a) * $q) * self::S);
        }
        imagefilledpolygon($im, $pts, $col);
    }
}
