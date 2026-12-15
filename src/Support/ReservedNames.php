<?php
declare(strict_types=1);

namespace AfricaGates\Support;

/**
 * Names nobody may register, rename themselves to, or take as a handle, because they read
 * as the platform speaking (owner, Dec 2026: "block some names like Africa GATES, afg,
 * Afrovanguard and so on").
 *
 * Why this matters more than it looks: a post written AS Africa GATES carries the house seal
 * from a flag only staff can set (Social\OfficialPost), and that stops the SEAL being worn by
 * anybody else — but a member called "Africa GATES" with a photo of the logo, writing "send
 * the fee to this account" in a private message, needs no seal to be believed. So the name
 * itself is refused at every door a member can type one into.
 *
 * Matching is done on a FOLDED form, because the obvious evasions are the ones people try
 * first: case, spaces and punctuation ("A.F.G", "Africa-Gates"), look-alike digits and
 * symbols ("Afr1ca Gat3s", "@frovanguard"), and accents. Two kinds of rule:
 *   · BRAND words are refused wherever they appear ("Africa GATES Support", "TheAfrovanguard");
 *   · ROLE words are refused only as the WHOLE name ("Admin", "Moderator") — a real person
 *     can be called "Adminah", and "Staff" inside a longer name is somebody's surname.
 *
 * One list, one function: Handles, UserAccountService and PartnerOrg all ask here, so a
 * name refused at registration cannot be taken as a handle or an organisation instead.
 */
final class ReservedNames
{
    /** Refused anywhere inside the folded name. */
    // Not "agates": "Maria Gates" folds to "mariagates", and a brand list that refuses real
    // people's surnames fails in the direction nobody reports.
    public const BRAND = ['africagates', 'afrovanguard', 'gatesaward'];

    /** Refused as the whole folded name (or the whole name plus "team"/"official"/"support"). */
    public const ROLE = ['afg', 'gates', 'admin', 'administrator', 'moderator', 'mod', 'support', 'helpdesk',
        'help', 'official', 'staff', 'team', 'judge', 'judges', 'system', 'root', 'api', 'null',
        'security', 'verify', 'verification', 'billing', 'payments', 'noreply'];

    public const MESSAGE = 'That name is reserved for Africa GATES itself. Please use your own name.';

    /** Lower-case ASCII letters and digits only, with look-alikes folded to the letter they mimic. */
    public static function fold(string $s): string
    {
        if (class_exists(\Transliterator::class)) {
            $t = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            if ($t) $s = (string) $t->transliterate($s);
        }
        $s = strtolower($s);
        $s = strtr($s, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'l']);
        // "l" and "i" are the same stroke in most fonts on a phone.
        $s = str_replace('l', 'i', (string) preg_replace('/[^a-z]+/', '', $s));
        return $s;
    }

    public static function isReserved(string $name): bool
    {
        $f = self::fold($name);
        if ($f === '') return false;
        foreach (self::BRAND as $b) {
            if (str_contains($f, self::fold($b))) return true;
        }
        $roles = array_map(static fn (string $r): string => self::fold($r), self::ROLE);
        if (in_array($f, $roles, true)) return true;
        // "AFG Team", "Official Support", "The Admin": a role word dressed up is still a role.
        foreach (['the', 'team', 'official', 'support', 'helpdesk', 'desk', 'ng', 'africa'] as $pad) {
            $pad = self::fold($pad);
            foreach ($roles as $r) {
                if ($f === $pad . $r || $f === $r . $pad) return true;
            }
        }
        return false;
    }
}
