<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders a certificate row to HTML / PDF (A4 landscape, dompdf).
 *
 * Design ("geometric", see docs/CERTIFICATES.md): a white centre column with
 * the content, framed by two panels of geometric tiles in a calm two-shade
 * palette per tier, with a rare accent colour that matches the seal.
 *
 * dompdf notes:
 *  - CSS 2.1 only (no flexbox/grid): everything is absolutely positioned in
 *    CSS pixels on a 1123 × 794 px page (A4 landscape at 96 dpi).
 *  - Artwork (tile panels, seal) is SVG built here, drawn 1:1 because
 *    php-svg-lib ignores viewBox scaling. Seal text is HTML laid over it.
 *  - Fonts are embedded from resources/fonts so names such as
 *    "Adébáyọ" render correctly.
 */
class CertificateRenderer
{
    public const PAGE_W  = 1123;
    public const PAGE_H  = 794;
    public const PANEL_W = 168;          // 3 tiles of 56 px per side panel
    private const TILE   = 56;

    /** Wording and colours per tier. pattern = [base, tone, accent]. */
    private const TIERS = [
        'winner' => [
            'title' => 'Certificate of Award', 'sub' => 'of Award', 'label' => 'Winner',
            'seal'  => 'WINNER', 'seal_color' => '#f3b416', 'pattern' => ['#10292C', '#1b3f3d', '#f3b416'],
        ],
        'runner_up' => [
            'title' => 'Certificate of Distinction', 'sub' => 'of Distinction', 'label' => 'Runner-up',
            'seal'  => 'RUNNER-UP', 'seal_color' => '#c4d0d0', 'pattern' => ['#2f3a3d', '#3f4c50', '#c4d0d0'],
        ],
        'shortlisted' => [
            'title' => 'Certificate of Nomination', 'sub' => 'of Nomination', 'label' => 'Official Nominee',
            'seal'  => 'NOMINEE', 'seal_color' => '#237b22', 'pattern' => ['#1f6b22', '#28802a', '#b9e3b5'],
        ],
        'participation' => [
            'title' => 'Certificate of Participation', 'sub' => 'of Participation', 'label' => 'Community Nomination',
            'seal'  => 'COMMUNITY', 'seal_color' => '#7FC87C', 'pattern' => ['#eef7ed', '#e0f0de', '#b9dfb6'],
        ],
    ];

    /** Defaults used until an admin sets the signatories. */
    public const DEFAULT_SIGNATORIES = [
        1 => ['name' => 'Babatunde Adeola', 'title' => 'Convener, Africa GATES'],
        2 => ['name' => '', 'title' => ''],
    ];

    /** Honorifics left out of the script signature ("Dr Babatunde Adeola" → "B. Adeola"). */
    private const HONORIFICS = ['mr', 'mrs', 'ms', 'miss', 'dr', 'prof', 'professor', 'engr', 'eng', 'chief', 'hon',
        'sir', 'dame', 'alhaji', 'alhaja', 'arc', 'barr', 'rev', 'pst', 'pastor', 'hrh', 'oba', 'otunba', 'mallam'];

    private string $root;
    private ?Environment $twig = null;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? dirname(__DIR__, 2);
    }

    public static function tierMeta(string $tier): array
    {
        return self::TIERS[$tier] ?? self::TIERS['participation'];
    }

    /**
     * Signatories as printed (Admin → Certificates → Signatories). Each has
     * name, title, image (public path of an uploaded signature or null) and
     * script (the name as drawn when there is no image). Only signatories
     * with a name are returned.
     *
     * @return list<array{slot:int,name:string,title:string,image:?string,script:string}>
     */
    public static function signatories(): array
    {
        $get = static function (string $k): ?string {
            try {
                $v = DB::table('gates_settings')->where('key_name', $k)->value('value');
                return $v === null ? null : trim((string) $v);
            } catch (\Throwable $e) {
                return null;
            }
        };
        $out = [];
        foreach (self::DEFAULT_SIGNATORIES as $slot => $def) {
            $name  = $get("certificate_sig{$slot}_name");
            $title = $get("certificate_sig{$slot}_title");
            // Slot 1 falls back to the default convener when never set or cleared.
            $name  = ($name === null || ($name === '' && $slot === 1)) ? $def['name'] : $name;
            $title = ($title === null || $title === '') ? ($name === $def['name'] ? $def['title'] : '') : $title;
            if ($name === '') continue;
            $img = $get("certificate_sig{$slot}_image");
            $out[] = [
                'slot'   => $slot,
                'name'   => $name,
                'title'  => $title,
                'image'  => $img !== null && $img !== '' ? $img : null,
                'script' => self::scriptName($name),
            ];
        }
        return $out;
    }

    /**
     * How a name is written as a signature: honorifics and post-nominals
     * dropped, then first initial + surname ("Babatunde Adeola" → "B. Adeola").
     * A single name is used as is.
     */
    public static function scriptName(string $name): string
    {
        $name  = trim((string) preg_replace('/\s*,.*$/u', '', $name));          // ", PhD", ", mni"
        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while (count($words) > 1 && in_array(mb_strtolower(rtrim($words[0], '.')), self::HONORIFICS, true)) {
            array_shift($words);
        }
        if (count($words) <= 1) return $words[0] ?? '';
        return mb_strtoupper(mb_substr($words[0], 0, 1)) . '. ' . end($words);
    }

    /* ══════════════════════════════════════════════════════════
       OUTPUT
    ══════════════════════════════════════════════════════════ */

    public function html(object $c, string $baseUrl = ''): string
    {
        $baseUrl = rtrim($baseUrl !== '' ? $baseUrl : CertificateService::baseUrl(), '/');
        $tier    = (string) $c->tier;
        $meta    = self::tierMeta($tier);
        $verify  = $baseUrl . '/certificate/' . $c->code;

        $c = clone $c;
        // Precompose accents where Unicode allows (dompdf does no mark positioning).
        if (class_exists(\Normalizer::class)) {
            $c->recipient_name = \Normalizer::normalize((string) $c->recipient_name, \Normalizer::FORM_C) ?: $c->recipient_name;
        }
        $len = mb_strlen((string) $c->recipient_name);
        $nameSize = $len <= 26 ? 42 : ($len <= 34 ? 36 : ($len <= 44 ? 30 : 24));

        $sigs = array_slice(self::signatories(), 0, 2);
        foreach ($sigs as &$s) {
            $s['image_uri'] = $s['image'] ? $this->signatureUri($s['image']) : null;
        }
        unset($s);

        [$base, $tone, $accent] = $meta['pattern'];
        return $this->twig()->render('certificates/certificate.twig', [
            'c'          => $c,
            'meta'       => $meta,
            'tier'       => $tier,
            'name_size'  => $nameSize,
            'issued_on'  => Carbon::parse((string) $c->issued_at),
            'edition'    => trim(($c->programme_title ?? '') . ' ' . ($c->cycle_year ?? '')),
            'verify_host'=> preg_replace('#^https?://#', '', $baseUrl) . '/certificate',
            'left_uri'   => self::svgUri(self::panelSvg($base, $tone, $accent, $this->seed($c, 'L'), $tier === 'participation')),
            'right_uri'  => self::svgUri(self::panelSvg($base, $tone, $accent, $this->seed($c, 'R'), $tier === 'participation')),
            'seal_uri'   => self::svgUri(self::sealSvg($meta['seal_color'])),
            'qr_uri'     => $this->qrUri($verify),
            'logo_uri'   => $this->logoUri(),
            'signatories'=> $sigs,
            'font_dir'   => $this->root . '/resources/fonts',
            'panel_w'    => self::PANEL_W,
        ]);
    }

    /** PDF bytes. A fresh Dompdf per document (safe for batch generation). */
    public function pdf(object $c, string $baseUrl = ''): string
    {
        $cache = $this->root . '/var/cache/dompdf';
        if (!is_dir($cache)) @mkdir($cache, 0775, true);

        $o = new Options();
        $o->setChroot([$this->root]);
        $o->setIsRemoteEnabled(false);
        $o->setIsPhpEnabled(false);
        $o->setIsJavascriptEnabled(false);
        $o->setFontDir($cache);
        $o->setFontCache($cache);
        $o->setTempDir($cache);
        $o->setDefaultFont('DM Sans');
        $o->setIsFontSubsettingEnabled(true);
        $o->setDpi(96);
        // dompdf sizes line boxes from the font bounding box; the latin-ext
        // subsets (tall stacked accents) inflate it. 0.8 restores true leading.
        $o->setFontHeightRatio(0.8);

        $pdf = new Dompdf($o);
        $pdf->setPaper('A4', 'landscape');
        $pdf->loadHtml($this->html($c, $baseUrl), 'UTF-8');
        $pdf->addInfo('Title', self::tierMeta((string) $c->tier)['title'] . ' — ' . $c->recipient_name);
        $pdf->addInfo('Author', 'Africa GATES');
        $pdf->addInfo('Subject', 'Certificate ' . $c->code);
        $pdf->render();
        return (string) $pdf->output();
    }

    /**
     * Build a ZIP of PDFs for many certificates. Returns the temp file path —
     * the caller streams then deletes it.
     *
     * @param iterable<object> $certs
     */
    public function zip(iterable $certs, string $baseUrl = ''): string
    {
        $path = tempnam(sys_get_temp_dir(), 'agcert');
        $zip  = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create ZIP archive');
        }
        foreach ($certs as $c) {
            $zip->addFromString(self::fileName($c), $this->pdf($c, $baseUrl));
        }
        $zip->close();
        return $path;
    }

    public static function fileName(object $c): string
    {
        $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $c->recipient_name) ?: 'recipient'), '-'));
        return sprintf('%s-%s-%s.pdf', $c->code, $c->tier, $slug ?: 'recipient');
    }

    /** A realistic sample row for design previews (never stored; printed SAMPLE). */
    public static function sample(string $tier): object
    {
        $tier = in_array($tier, CertificateService::TIERS, true) ? $tier : 'shortlisted';
        return (object) [
            'id' => 0, 'code' => 'AG-' . date('Y') . '-SMPL-PRVW', 'tier' => $tier,
            'recipient_name' => 'Ngozi Adébáyọ Okonkwo',
            'category_title' => 'Volunteer Service Award',
            'programme_title' => 'Africa GATES Awards', 'cycle_year' => (int) date('Y'), 'edition_label' => null,
            'issued_at' => Carbon::now()->toDateTimeString(), 'revoked_at' => null,
        ];
    }

    /* ══════════════════════════════════════════════════════════
       ARTWORK
    ══════════════════════════════════════════════════════════ */

    /**
     * One side panel of geometric tiles: mostly two close shades, with the
     * accent on roughly one tile in seven so the panel stays calm.
     */
    public static function panelSvg(string $base, string $tone, string $accent, int $seed, bool $sparse = false): string
    {
        $S = self::TILE; $W = self::PANEL_W; $H = self::PAGE_H;
        $kinds = array_merge(array_fill(0, 5, 'quarter'), array_fill(0, 4, 'half'), ['tri', 'dot', 'ring'],
            array_fill(0, $sparse ? 4 : 3, 'none'));
        mt_srand($seed);
        $o = sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">', $W, $H, $W, $H);
        $o .= sprintf('<rect x="0" y="0" width="%d" height="%d" fill="%s"/>', $W, $H, $base);
        for ($row = 0; $row * $S < $H; $row++) {
            for ($col = 0; $col * $S < $W; $col++) {
                $x = $col * $S; $y = $row * $S; $h = $S / 2;
                $bg = mt_rand(0, 99) < 65 ? $base : $tone;
                $fg = mt_rand(0, 99) < 14 ? $accent : ($bg === $base ? $tone : $base);
                $kind = $kinds[mt_rand(0, count($kinds) - 1)];
                $rot  = mt_rand(0, 3);
                // Tiles overlap by half a pixel so no hairline seams show.
                $o .= sprintf('<rect x="%.1f" y="%.1f" width="%d" height="%d" fill="%s"/>', $x - 0.5, $y - 0.5, $S + 1, $S + 1, $bg);
                $o .= match ($kind) {
                    'quarter' => sprintf('<path d="%s" fill="%s"/>', [
                        "M$x $y L" . ($x + $S) . " $y A$S $S 0 0 1 $x " . ($y + $S) . ' Z',
                        'M' . ($x + $S) . " $y L" . ($x + $S) . ' ' . ($y + $S) . " A$S $S 0 0 1 $x $y Z",
                        'M' . ($x + $S) . ' ' . ($y + $S) . " L$x " . ($y + $S) . " A$S $S 0 0 1 " . ($x + $S) . " $y Z",
                        "M$x " . ($y + $S) . " L$x $y A$S $S 0 0 1 " . ($x + $S) . ' ' . ($y + $S) . ' Z',
                    ][$rot], $fg),
                    'half' => sprintf('<path d="%s" fill="%s"/>', [
                        "M$x $y A$h $h 0 0 1 $x " . ($y + $S) . ' Z',
                        'M' . ($x + $S) . " $y A$h $h 0 0 0 " . ($x + $S) . ' ' . ($y + $S) . ' Z',
                        "M$x $y A$h $h 0 0 0 " . ($x + $S) . " $y Z",
                        "M$x " . ($y + $S) . " A$h $h 0 0 1 " . ($x + $S) . ' ' . ($y + $S) . ' Z',
                    ][$rot], $fg),
                    'tri' => sprintf('<path d="%s" fill="%s"/>', [
                        "M$x $y L" . ($x + $S) . " $y L$x " . ($y + $S) . ' Z',
                        'M' . ($x + $S) . " $y L" . ($x + $S) . ' ' . ($y + $S) . " L$x $y Z",
                        'M' . ($x + $S) . ' ' . ($y + $S) . " L$x " . ($y + $S) . ' L' . ($x + $S) . " $y Z",
                        "M$x " . ($y + $S) . " L$x $y L" . ($x + $S) . ' ' . ($y + $S) . ' Z',
                    ][$rot], $fg),
                    'dot'  => sprintf('<circle cx="%.1f" cy="%.1f" r="%.1f" fill="%s"/>', $x + $h, $y + $h, $S * 0.3, $fg),
                    'ring' => sprintf('<circle cx="%.1f" cy="%.1f" r="%.1f" fill="none" stroke="%s" stroke-width="%.1f"/>',
                        $x + $h, $y + $h, $S * 0.3, $fg, $S * 0.14),
                    default => '',
                };
            }
        }
        mt_srand();
        return $o . '</svg>';
    }

    /** Starburst seal (no text: the text is HTML laid over it). 140 × 140 px. */
    public static function sealSvg(string $color): string
    {
        $pts = [];
        for ($i = 0; $i < 80; $i++) {
            $a = M_PI * $i / 40;
            $r = $i % 2 === 0 ? 64 : 58;
            $pts[] = sprintf('%.1f,%.1f', 70 + $r * sin($a), 70 - $r * cos($a));
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" width="140" height="140" viewBox="0 0 140 140">'
            . '<polygon points="' . implode(' ', $pts) . '" fill="' . $color . '"/>'
            . '<circle cx="70" cy="70" r="50" fill="#ffffff"/>'
            . '<circle cx="70" cy="70" r="45" fill="none" stroke="' . $color . '" stroke-width="1.5"/>'
            . '</svg>';
    }

    /** Same certificate, same pattern: seeded from the code. */
    private function seed(object $c, string $side): int
    {
        return (int) (crc32((string) $c->tier . $side) & 0x7fffffff);
    }

    private function qrUri(string $url): string
    {
        $o = new QROptions([
            'outputType'   => QROutputInterface::GDIMAGE_PNG,
            'eccLevel'     => EccLevel::M,
            'scale'        => 8,
            'addQuietzone' => true,
            'quietzoneSize'=> 1,
            'outputBase64' => true,
        ]);
        return (new QRCode($o))->render($url);
    }

    /**
     * An uploaded signature, read from public/uploads only (never an
     * arbitrary path from the settings table), as a data URI.
     */
    private function signatureUri(string $publicPath): ?string
    {
        $uploads = realpath($this->root . '/public/uploads');
        $file    = realpath($this->root . '/public/' . ltrim($publicPath, '/'));
        if (!$uploads || !$file || !str_starts_with($file, $uploads . DIRECTORY_SEPARATOR) || !is_file($file)) return null;
        $mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', default => null,
        };
        return $mime ? 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($file)) : null;
    }

    private function logoUri(): ?string
    {
        // Transparent ink extracted from public/assets/img/gates-logo.png.
        $f = $this->root . '/resources/certificates/logo.png';
        return is_file($f) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($f)) : null;
    }

    private static function svgUri(string $svg): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    private function twig(): Environment
    {
        return $this->twig ??= new Environment(new FilesystemLoader($this->root . '/templates'), [
            'autoescape' => 'html',
            'cache'      => false,
        ]);
    }
}
