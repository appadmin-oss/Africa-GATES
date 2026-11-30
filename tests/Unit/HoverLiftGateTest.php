<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A movement on :hover belongs to devices that can hover (30 Nov 2026).
 *
 * On a phone `:hover` sticks after a tap: a card that lifts or slides on hover stays lifted
 * under the finger until something else is touched, which reads as a stuck or broken state.
 * Six public rules did it (home's award cards and features, Love Exchange's buttons and
 * routes, the events types, the shop's quick picks, a document's reference arrows). A rule
 * whose selector carries :hover and whose body sets `transform` must sit inside
 * `@media (hover:hover)`. Colour changes on hover are untouched: they do not move anything.
 */
final class HoverLiftGateTest extends TestCase
{
    /** @return list<string> "file:line selector" for each ungated hover transform */
    public static function offences(string $css, string $label): array
    {
        $out = [];
        $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        $stack = [];   // one frame per open block: is it a hover media query?
        $sel = '';
        $len = strlen($css);
        $line = 1;
        for ($i = 0; $i < $len; $i++) {
            $c = $css[$i];
            if ($c === "\n") $line++;
            if ($c === '{') {
                $head = trim($sel);
                $isHoverMedia = (bool) preg_match('/^@media[^{]*\(\s*hover\s*:\s*hover\s*\)/i', $head);
                $inHover = $isHoverMedia || in_array(true, array_column($stack, 'hover'), true);
                $j = strpos($css, '}', $i);
                $body = $j === false ? '' : substr($css, $i + 1, $j - $i - 1);
                if (!str_starts_with($head, '@') && str_contains($head, ':hover')
                    && preg_match('/(^|[;\s])transform\s*:/', $body) && !$inHover) {
                    $out[] = $label . ':' . $line . ' ' . preg_replace('/\s+/', ' ', $head);
                }
                $stack[] = ['hover' => $isHoverMedia];
                $sel = '';
            } elseif ($c === '}') {
                array_pop($stack);
                $sel = '';
            } elseif ($c === ';') {
                $sel = '';
            } else {
                $sel .= $c;
            }
        }
        return $out;
    }

    public function test_no_public_hover_moves_anything_on_a_touch_screen(): void
    {
        $root = dirname(__DIR__, 2) . '/public/assets/css/';
        $files = array_merge(glob($root . 'components/*.css') ?: [], [$root . 'components.css', $root . 'shell.css']);
        $bad = [];
        foreach ($files as $f) {
            if (basename($f) === 'celebration.css') continue;   // the handoff's engine, kept byte-for-byte (CelebrationTest)
            $bad = array_merge($bad, self::offences((string) file_get_contents($f), str_replace($root, '', $f)));
        }
        $this->assertSame([], $bad);
    }

    public function test_the_sweep_names_a_planted_lift_and_excuses_a_gated_one(): void
    {
        $this->assertCount(1, self::offences(".x:hover{ transform:translateY(-3px) }", 'p'));
        $this->assertCount(0, self::offences("@media (hover:hover){ .x:hover{ transform:translateY(-3px) } }", 'p'));
        $this->assertCount(0, self::offences(".x:hover{ color:red }", 'p'));
        $this->assertCount(1, self::offences("@media (min-width:600px){ .x:hover .y{ transform:scale(1.1) } }", 'p'));
    }
}
