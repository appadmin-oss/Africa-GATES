<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\NomineeKind;

/**
 * WHAT KIND OF PROFILE THIS IS — wider than person / organisation / business, and worked out
 * from what the platform already knows (owner, 14 Dec 2026: "broaden this and make this smarter").
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * A FAMILY IS A FACT; AN ARCHETYPE IS A READING
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * The FAMILY — person, organisation, business — is what the nomination said
 * (`gates_nominations.nominee_kind`) or what the registry profile was registered as, and it
 * is never overruled by a guess: a choir is not a person because its category says "artist".
 *
 * The ARCHETYPE within it — creative, educator, faith leader, NGO, school, media house … — is
 * read from the words around the nominee: the category they stand in, the award, their
 * tagline, their organisation. It decides how the profile is laid out (which tab leads, what
 * the tabs are called, what the head says they are) and the schema.org type a search engine
 * is told — `EducationalOrganization` for a school, `NGO` for a non-profit, `SportsTeam` …
 * which is what lets a result read as the thing it is rather than as "a page about a name".
 *
 * A reading can be wrong, so staff can set it (`gates_handles.archetype`), and a set value
 * always wins. With nothing to go on the answer is the family's general archetype — never
 * a confident wrong one: a keyword must actually appear to count.
 *
 * Nothing here invents a figure. Tabs show what exists — posts, documented impact,
 * recognition, the business showcase — and an archetype only changes their order and names.
 */
final class ProfileKind
{
    /**
     * key => family, the label a reader sees, the schema.org type, the words that suggest it,
     * and the profile's tab order (from posts, impact, recognition, about, business).
     * `posts` is what that kind of account calls its posts.
     *
     * @var array<string,array{family:string,label:string,schema:string,words:list<string>,tabs:list<string>,posts:string}>
     */
    public const ALL = [
        // ── People ──
        'changemaker'   => ['family' => 'person', 'label' => 'Changemaker', 'schema' => 'Person', 'words' => [], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Posts'],
        'creative'      => ['family' => 'person', 'label' => 'Creative', 'schema' => 'Person', 'words' => ['artist', 'music', 'musician', 'singer', 'song', 'film', 'actor', 'actress', 'creative', 'art', 'arts', 'design', 'designer', 'fashion', 'photograph', 'poet', 'poetry', 'writer', 'author', 'comedian', 'dance', 'dancer', 'producer', 'gospel', 'choir', 'content creator', 'influencer'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Posts'],
        'educator'      => ['family' => 'person', 'label' => 'Educator', 'schema' => 'Person', 'words' => ['teacher', 'educator', 'education', 'lecturer', 'tutor', 'mentor', 'literacy', 'stem', 'classroom', 'principal'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Lessons'],
        'faith_leader'  => ['family' => 'person', 'label' => 'Faith leader', 'schema' => 'Person', 'words' => ['pastor', 'reverend', 'bishop', 'imam', 'minister', 'clergy', 'evangelist', 'faith', 'ministry', 'worship', 'church', 'mosque'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Messages'],
        'health_worker' => ['family' => 'person', 'label' => 'Health worker', 'schema' => 'Person', 'words' => ['doctor', 'nurse', 'health', 'medical', 'medicine', 'midwife', 'pharmac', 'clinic', 'mental health', 'public health'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'athlete'       => ['family' => 'person', 'label' => 'Athlete', 'schema' => 'Person', 'words' => ['athlete', 'sport', 'sports', 'football', 'footballer', 'boxing', 'boxer', 'runner', 'athletics', 'basketball', 'coach', 'olympi', 'paralympi'], 'tabs' => ['recognition', 'posts', 'impact', 'about'], 'posts' => 'Updates'],
        'leader'        => ['family' => 'person', 'label' => 'Public leader', 'schema' => 'Person', 'words' => ['leader', 'leadership', 'governance', 'public service', 'public servant', 'politic', 'diplomat', 'legislator', 'senator', 'governor', 'policy', 'civic'], 'tabs' => ['impact', 'recognition', 'posts', 'about'], 'posts' => 'Statements'],
        'innovator'     => ['family' => 'person', 'label' => 'Innovator', 'schema' => 'Person', 'words' => ['innovat', 'tech', 'technology', 'engineer', 'scientist', 'science', 'research', 'researcher', 'inventor', 'developer', 'digital', 'ai ', 'startup'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'entrepreneur'  => ['family' => 'person', 'label' => 'Entrepreneur', 'schema' => 'Person', 'words' => ['entrepreneur', 'founder', 'business owner', 'ceo', 'enterprise', 'trader', 'sme'], 'tabs' => ['business', 'impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'youth'         => ['family' => 'person', 'label' => 'Young achiever', 'schema' => 'Person', 'words' => ['youth', 'young', 'student', 'under 30', 'under-30', 'teen', 'child', 'children', 'pupil', 'scholar'], 'tabs' => ['recognition', 'impact', 'posts', 'about'], 'posts' => 'Updates'],
        'activist'      => ['family' => 'person', 'label' => 'Activist', 'schema' => 'Person', 'words' => ['activist', 'advocate', 'advocacy', 'human rights', 'rights', 'campaigner', 'climate', 'environment', 'gender', 'women', 'humanitarian', 'volunteer', 'community'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Posts'],
        'journalist'    => ['family' => 'person', 'label' => 'Journalist', 'schema' => 'Person', 'words' => ['journalist', 'journalism', 'reporter', 'broadcaster', 'presenter', 'media personality', 'editor', 'columnist', 'podcaster'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Stories'],

        // ── Organisations ──
        'organisation'     => ['family' => 'organisation', 'label' => 'Organisation', 'schema' => 'Organization', 'words' => [], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'ngo'              => ['family' => 'organisation', 'label' => 'Non-profit', 'schema' => 'NGO', 'words' => ['ngo', 'non-profit', 'nonprofit', 'charity', 'foundation', 'humanitarian', 'relief', 'development', 'initiative', 'trust'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'faith_org'        => ['family' => 'organisation', 'label' => 'Faith organisation', 'schema' => 'Organization', 'words' => ['church', 'mosque', 'ministry', 'ministries', 'parish', 'diocese', 'fellowship', 'choir', 'gospel', 'worship', 'faith'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Messages'],
        'school'           => ['family' => 'organisation', 'label' => 'School', 'schema' => 'EducationalOrganization', 'words' => ['school', 'college', 'university', 'academy', 'polytechnic', 'institute', 'education', 'campus'], 'tabs' => ['impact', 'recognition', 'posts', 'about'], 'posts' => 'News'],
        'health_org'       => ['family' => 'organisation', 'label' => 'Health organisation', 'schema' => 'MedicalOrganization', 'words' => ['hospital', 'clinic', 'health', 'medical', 'maternity', 'pharmacy'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'public_body'      => ['family' => 'organisation', 'label' => 'Public body', 'schema' => 'GovernmentOrganization', 'words' => ['ministry of', 'agency', 'commission', 'government', 'state', 'local government', 'council', 'parastatal', 'police', 'army'], 'tabs' => ['impact', 'recognition', 'posts', 'about'], 'posts' => 'Notices'],
        'media_org'        => ['family' => 'organisation', 'label' => 'Media house', 'schema' => 'NewsMediaOrganization', 'words' => ['media', 'radio', 'tv', 'television', 'newspaper', 'news', 'magazine', 'broadcast', 'podcast', 'publication'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Stories'],
        'community_group'  => ['family' => 'organisation', 'label' => 'Community group', 'schema' => 'Organization', 'words' => ['community', 'association', 'cooperative', 'co-operative', 'club', 'union', 'network', 'collective', 'group', 'society', 'alumni'], 'tabs' => ['impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'creative_group'   => ['family' => 'organisation', 'label' => 'Creative group', 'schema' => 'PerformingGroup', 'words' => ['band', 'choir', 'ensemble', 'orchestra', 'troupe', 'theatre', 'dance group', 'studio', 'production'], 'tabs' => ['posts', 'impact', 'recognition', 'about'], 'posts' => 'Posts'],
        'sports_team'      => ['family' => 'organisation', 'label' => 'Sports team', 'schema' => 'SportsTeam', 'words' => ['fc', 'football club', 'team', 'sports club', 'squad'], 'tabs' => ['recognition', 'posts', 'impact', 'about'], 'posts' => 'Updates'],

        // ── Businesses ──
        'business'          => ['family' => 'business', 'label' => 'Business', 'schema' => 'Organization', 'words' => [], 'tabs' => ['business', 'impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'social_enterprise' => ['family' => 'business', 'label' => 'Social enterprise', 'schema' => 'Organization', 'words' => ['social enterprise', 'social impact', 'impact', 'sustainab', 'green', 'circular', 'inclusive', 'community'], 'tabs' => ['impact', 'business', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
        'local_business'    => ['family' => 'business', 'label' => 'Local business', 'schema' => 'LocalBusiness', 'words' => ['shop', 'store', 'restaurant', 'kitchen', 'salon', 'bakery', 'hotel', 'boutique', 'market', 'catering', 'local business', 'sme'], 'tabs' => ['business', 'posts', 'impact', 'recognition', 'about'], 'posts' => 'Updates'],
        'company'           => ['family' => 'business', 'label' => 'Company', 'schema' => 'Corporation', 'words' => ['company', 'limited', 'ltd', 'plc', 'corporate', 'bank', 'telecom', 'brand', 'manufactur', 'industry', 'group'], 'tabs' => ['business', 'impact', 'posts', 'recognition', 'about'], 'posts' => 'News'],
        'tech_company'      => ['family' => 'business', 'label' => 'Tech company', 'schema' => 'Corporation', 'words' => ['tech', 'technology', 'fintech', 'software', 'app', 'digital', 'startup', 'platform', 'agritech', 'edtech', 'healthtech'], 'tabs' => ['business', 'impact', 'posts', 'recognition', 'about'], 'posts' => 'Updates'],
    ];

    /** The general archetype of each family — the answer when nothing more is known. */
    public const DEFAULT = ['person' => 'changemaker', 'organisation' => 'organisation', 'business' => 'business'];

    /** What each tab is called, before an archetype renames `posts`. */
    // 'impact' is labelled Works (owner, Dec 2026): checked evidence AND the verified works the
    // holder posted, in one tab. The key stays, so every ?tab=impact link still lands.
    public const TAB_WORDS = ['posts' => 'Posts', 'impact' => 'Works', 'recognition' => 'Recognition', 'about' => 'About', 'business' => 'Business'];

    /** The family from a stored word: a profile's type or a nomination's kind. */
    public static function family(?string $word): string
    {
        $w = strtolower(trim((string) $word));
        if ($w === 'individual') return 'person';
        return in_array($w, [NomineeKind::PERSON, NomineeKind::ORGANISATION, NomineeKind::BUSINESS], true) ? $w : 'person';
    }

    /** @return list<string> the archetypes a family may take, its default first */
    public static function forFamily(string $family): array
    {
        $out = [];
        foreach (self::ALL as $k => $a) if ($a['family'] === $family) $out[] = $k;
        return $out;
    }

    /**
     * The archetype, from what is known. A stored choice wins if it belongs to the family.
     *
     * The category title counts most — it is the award's own statement of what this nominee
     * is being recognised as — then the organisation (an organisation's name says what it is:
     * "… Primary School", "… Foundation"), the tagline, and last the award's title.
     *
     * @param array{category?:string,programme?:string,tagline?:string,organisation?:string,name?:string} $text
     */
    public static function infer(string $family, array $text, ?string $stored = null): string
    {
        if ($stored !== null && isset(self::ALL[$stored]) && self::ALL[$stored]['family'] === $family) return $stored;

        $weights = ['category' => 3.0, 'organisation' => 2.0, 'name' => 2.0, 'tagline' => 1.5, 'programme' => 1.0];
        $best = self::DEFAULT[$family] ?? 'changemaker';
        $top = 0.0;
        foreach (self::ALL as $key => $a) {
            if ($a['family'] !== $family || $a['words'] === []) continue;
            $score = 0.0;
            foreach ($weights as $field => $w) {
                // An organisation's own NAME is evidence of what it is; a person's is not.
                if ($field === 'name' && $family === 'person') continue;
                $hay = ' ' . strtolower((string) ($text[$field] ?? '')) . ' ';
                if (trim($hay) === '') continue;
                foreach ($a['words'] as $word) {
                    if (self::has($hay, $word)) { $score += $w; break; }
                }
            }
            if ($score > $top) { $top = $score; $best = $key; }
        }
        return $best;
    }

    /** The tabs this archetype shows, in its order, with their words. @return array<string,string> */
    public static function tabs(string $archetype, bool $hasBusiness): array
    {
        $a = self::ALL[$archetype] ?? self::ALL['changemaker'];
        $order = $a['tabs'];
        // Anybody with a business showcase has a Business tab, whatever kind they are — a
        // teacher who runs a bakery still runs a bakery. It goes before About.
        if ($hasBusiness && !in_array('business', $order, true)) array_splice($order, (int) array_search('about', $order, true), 0, ['business']);
        $out = [];
        foreach ($order as $t) {
            if ($t === 'business' && !$hasBusiness) continue;
            $out[$t] = $t === 'posts' ? $a['posts'] : self::TAB_WORDS[$t];
        }
        return $out;
    }

    public static function label(string $archetype): string
    {
        return self::ALL[$archetype]['label'] ?? 'Changemaker';
    }

    public static function schemaType(string $archetype): string
    {
        return self::ALL[$archetype]['schema'] ?? 'Person';
    }

    /** A word at a word boundary, so "art" does not find "partner" and "tv" not "activist". */
    private static function has(string $hay, string $word): bool
    {
        $w = strtolower($word);
        // A stem (no trailing letter boundary) is written ending in a letter that marks it:
        // 'innovat', 'pharmac' … — matched as a prefix of a word.
        $stem = in_array($w, ['innovat', 'pharmac', 'politic', 'olympi', 'paralympi', 'sustainab', 'manufactur', 'photograph'], true);
        $re = '/(?<![a-z0-9])' . preg_quote(trim($w), '/') . ($stem ? '' : '(?![a-z0-9])') . '/';
        return (bool) preg_match($re, $hay);
    }
}
