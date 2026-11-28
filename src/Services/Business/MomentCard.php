<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\FlierLayout;
use AfricaGates\Services\FlierRaster;
use AfricaGates\Services\FlierService;

/**
 * A MOMENT, AS AN IMAGE THE NOMINEE POSTS — sized for where people actually post: a WhatsApp or
 * Instagram STATUS (1080 × 1920, the full phone screen) and an Instagram or Facebook FEED post
 * (1080 × 1080). The landscape 1200 × 630 card (MilestoneCard/BackedCard) is a link preview and
 * is cropped to a sliver on a status, which is where a nominee's people are.
 *
 * Drawn with FlierRaster's hands (CLAUDE.md: one set of GD primitives — text measured against
 * the real face, baselines not boxes, cover-crop) and FlierLayout's palette, so a moment looks
 * like every other card this platform makes. Every word on it comes from {@see Moments::find()},
 * which only returns a moment the record holds; there is no way to ask this class for a card
 * that says something the platform did not record.
 */
final class MomentCard
{
    use FlierRaster;

    public const FORMATS = ['status' => [1080, 1920], 'square' => [1080, 1080]];

    /**
     * @param array{photo:string, name:string, title:string, sub:string, kicker:string, foot:string, link:string} $s
     */
    public function draw(array $s, string $format): ?string
    {
        if (!isset(self::FORMATS[$format]) || !function_exists('imagecreatetruecolor') || !FlierService::fontsPresent()['ok']) return null;
        [$W, $H] = self::FORMATS[$format];
        $tall = $format === 'status';
        $im = imagecreatetruecolor($W, $H);
        imagealphablending($im, true);
        $c = static function (string $hex) use ($im): int { [$r, $g, $b] = FlierLayout::rgb($hex); return (int) imagecolorallocate($im, $r, $g, $b); };
        $white = $c(FlierLayout::C_WHITE); $gold = $c(FlierLayout::C_GOLD); $mist = $c(FlierLayout::C_MIST); $muted = $c(FlierLayout::C_MUTED);
        $this->vGradient($im, 0, 0, $W, $H, FlierLayout::rgb(FlierLayout::C_BG_TOP), FlierLayout::rgb(FlierLayout::C_BG_BOTTOM));
        $bold = FlierService::fontPath('bold'); $disp = FlierService::fontPath('display'); $semi = FlierService::fontPath('semibold');
        $maxW = $W - 160;

        // The kicker: the award, at the top, centred.
        $y = $tall ? 240 : 120;
        $this->centred($im, $this->fitWidth($s['kicker'], $maxW, 34, $semi), 34, $semi, $gold, $W, $y);

        // The person, framed in gold.
        $ps = $tall ? 560 : 330;
        $px = (int) (($W - $ps) / 2); $py = $tall ? 330 : 170;
        $this->roundRect($im, $px - 10, $py - 10, $ps + 20, $ps + 20, 36, $gold);
        $src = $s['photo'] !== '' ? $this->loadPhoto($s['photo']) : null;
        if ($src) { $this->cover($im, $src, $px, $py, $ps, $ps); imagedestroy($src); }
        else {
            $this->roundRect($im, $px, $py, $ps, $ps, 28, $c(FlierLayout::C_PANEL));
            $ini = mb_strtoupper(implode('', array_map(static fn ($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($s['name'])) ?: [], 0, 2))));
            $size = $tall ? 180 : 120;
            $this->text($im, $ini, $size, $disp, $gold, $px + ($ps - $this->width($ini, $size, $disp)) / 2, $py + $ps / 2 + $size * 0.36);
        }

        // The moment itself, at display size, then who and where.
        $y = $py + $ps + ($tall ? 190 : 120);
        $size = $this->fitSize($s['title'], $maxW, $disp, $tall ? [120, 104, 88, 72, 60] : [88, 76, 64, 54, 46]);
        $this->centred($im, $s['title'], $size, $disp, $white, $W, $y);
        $y += $tall ? 110 : 76;
        foreach ($this->wrapMeasured($s['name'], $maxW, $tall ? 54 : 40, $semi, 2) as $l) {
            $this->centred($im, $l, $tall ? 54 : 40, $semi, $mist, $W, $y);
            $y += $tall ? 66 : 50;
        }
        $this->centred($im, $this->fitWidth($s['sub'], $maxW, $tall ? 34 : 28, $semi), $tall ? 34 : 28, $semi, $mist, $W, $y + ($tall ? 20 : 6));

        // The thanks and the way to vote, at the foot.
        $this->centred($im, $this->fitWidth($s['foot'], $maxW, $tall ? 40 : 32, $bold), $tall ? 40 : 32, $bold, $gold, $W, $H - ($tall ? 250 : 120));
        $this->centred($im, $this->fitWidth($s['link'], $maxW, $tall ? 30 : 24, $semi), $tall ? 30 : 24, $semi, $muted, $W, $H - ($tall ? 160 : 64));

        ob_start();
        imagepng($im, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($im);
        return $png === '' ? null : $png;
    }

    private function centred($im, string $s, float $size, string $font, int $colour, int $W, float $y): void
    {
        $this->text($im, $s, $size, $font, $colour, ($W - $this->width($s, $size, $font)) / 2, $y);
    }

    /** @param list<int> $sizes */
    private function fitSize(string $s, float $maxW, string $font, array $sizes): int
    {
        foreach ($sizes as $size) if ($this->width($s, $size, $font) <= $maxW) return $size;
        return (int) end($sizes);
    }

    /** The longest prefix that fits, with an ellipsis — measured, not counted (BackedCard). */
    private function fitWidth(string $s, float $maxW, float $size, string $font): string
    {
        if ($this->width($s, $size, $font) <= $maxW) return $s;
        $n = mb_strlen($s);
        while ($n > 1 && $this->width(mb_substr($s, 0, $n) . '…', $size, $font) > $maxW) $n--;
        return rtrim(mb_substr($s, 0, $n)) . '…';
    }
}
