<?php
declare(strict_types=1);

namespace AfricaGates\Services\Announcements;

use AfricaGates\Support\Translator;

/**
 * HOW THE ONE CARD LOOKS — the 27 Nov pop-up design (docs/handoff/PHASE-POPUP-CARDS.md)
 * dressed onto the card {@see Picker} chose. Picker decides WHETHER and WHICH; this decides
 * nothing about either, only the style, the tone, the small line above the headline and the
 * picture. One place, so the public card and staff's preview cannot be dressed differently.
 *
 * The design was drawn as its own system beside the Picker — five kinds with their own chooser
 * and their own memory table. Two choosers of one card is the fault this codebase keeps paying
 * for (CLAUDE.md, "one resolver"), so the design's chooser was not shipped: its looks are
 * mapped here onto the kinds the Picker already has, and its one new kind, "target reached",
 * is a personal moment ({@see PersonalMoments::target()}).
 *
 *   style   card    the 342px card (372 on a wide screen) with the picture standing BEHIND the
 *                   panel's top edge ("Santa treatment" — it rises out of the card)
 *           launch  staff's card WITH a picture of their own: the picture is the header
 *           sheet   "target reached": a bottom sheet on a phone, the count running up
 *   tone    green | gold — the hero's wash; two families at most on a card
 *   pic     the owner's 3D art for the kinds that have one, else the spark illustration the
 *           card already carried (staff chose it; it is theirs)
 */
final class CardLook
{
    /** The owner's 3D pictures: path, intrinsic width, height (so nothing jumps). */
    public const ART = [
        'megaphone' => ['/assets/img/popup/megaphone.webp', 900, 750],
        'trophy'    => ['/assets/img/popup/trophy.webp', 593, 600],
        'santa'     => ['/assets/img/popup/santa.webp', 759, 512],
        'thumbs-up' => ['/assets/img/popup/thumbs-up.webp', 637, 640],
        'target'    => ['/assets/img/popup/target.webp', 765, 699],
    ];

    /** Spark choices staff may leave as they are and still get the 3D picture: the default. */
    private const DEFAULT_ART = ['', 'megaphone-bold', 'megaphone-house'];

    /**
     * @param array<string,mixed> $c a card from Picker, Announcements::card() or PersonalMoments
     * @return array<string,mixed> the same card with style, tone, look, eyebrow and pic
     */
    public static function dress(array $c): array
    {
        $stat = (string) ($c['stat'] ?? '');
        $kind = str_starts_with($stat, 'p:') ? substr($stat, 2) : 'staff';
        $pic = null;

        if ($kind === 'staff') {
            if (!empty($c['image'])) {
                return $c + ['style' => 'launch', 'tone' => 'gold', 'look' => 'launch',
                             'eyebrow' => Translator::t('New on Africa GATES'), 'pic' => null];
            }
            $pic = in_array((string) ($c['art_key'] ?? ''), self::DEFAULT_ART, true) ? self::ART['megaphone'] : null;
            return $c + ['style' => 'card', 'tone' => 'green', 'look' => 'staff',
                         'eyebrow' => Translator::t('Announcement'), 'pic' => self::spark($pic, $c)];
        }

        [$look, $tone, $eyebrow, $art] = match ($kind) {
            'target'  => ['target', 'gold', 'Vote target', 'target'],
            'moment'  => ['moment', 'gold', 'Your nomination', 'trophy'],
            'result'  => ['moment', 'gold', 'Somebody you backed', 'trophy'],
            'brought' => ['staff', 'green', 'Thank you', 'megaphone'],
            'helped'  => ['moment', 'green', 'Your vote counted', null],
            'season'  => ['season', 'green', 'Season’s greetings', str_contains((string) ($c['key'] ?? ''), ':christmas') ? 'santa' : null],
            'welcome' => ['welcome', 'green', 'Welcome back', 'thumbs-up'],
            default   => ['moment', 'green', '', null],
        };
        return $c + ['style' => $look === 'target' ? 'sheet' : 'card', 'tone' => $tone, 'look' => $look,
                     'eyebrow' => $eyebrow !== '' ? Translator::t($eyebrow) : '',
                     'pic' => self::spark($art !== null ? self::ART[$art] : null, $c)];
    }

    /**
     * The 3D picture, or the spark illustration the card already had (no intrinsic size, so the
     * template sizes it by width alone).
     *
     * @param array{0:string,1:int,2:int}|null $three
     * @return array{0:string,1:int,2:int}|null
     */
    private static function spark(?array $three, array $c): ?array
    {
        if ($three !== null) return $three;
        $art = (string) ($c['art'] ?? '');
        return $art !== '' ? [$art, 0, 0] : null;
    }
}
