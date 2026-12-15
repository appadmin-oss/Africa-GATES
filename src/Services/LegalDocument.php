<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\Citation;
use AfricaGates\Support\CookieRegistry;
use AfricaGates\Support\DocText;
use AfricaGates\Support\Html;
use AfricaGates\Support\Slug;

/**
 * A legal document as something a reader can cite, copy and keep.
 *
 * ── THE PROBLEM THIS SOLVES ──────────────────────────────────────────────────
 *
 * The terms and the privacy policy are admin-authored HTML in `gates_legal_docs`,
 * and giving them the same Copy / Download / Cite the philosophy has looked like a
 * one-liner: run {@see DocText} over `body_html` and serve it.
 *
 * It is not, because on /privacy the rendered page is NOT `body_html`. It is
 * `body_html` plus an automated-processing disclosure generated from
 * {@see AiPrivacy::disclosure()} — a section that exists precisely because
 * hand-writing "we send nomination text to a third-party model" into the editable
 * body would go stale the first time a capability changed. A download of the body
 * alone would therefore have silently omitted the AI disclosure from the privacy
 * policy: the one section a reader most plausibly downloaded the document to keep.
 *
 * So {@see bodyHtml()} is the single source, and the page renders it too. The
 * disclosure markup moved out of `legal.twig` and into {@see disclosureHtml()} for
 * exactly that reason — one builder, so the page and the file cannot differ.
 *
 * ── ON "VERSION" FOR A POLICY ────────────────────────────────────────────────
 *
 * There is no version column on the table and one should not be invented here.
 * Policy documents are cited by effective date, not by semver, so the date IS the
 * version and every citation format says so. `updated_at` is the machine-readable
 * source; `updated_label` is what an administrator typed for humans, and the two
 * can legitimately differ ("8 August 2026" vs a timestamp), so the label is never
 * used where a date needs parsing.
 */
final class LegalDocument
{
    public const AUTHOR    = 'Africa GATES';
    public const PUBLISHER = 'Africa GATES — An Afrovanguard Initiative';

    /**
     * The document's full body: the authored HTML plus anything generated.
     *
     * Sanitized here rather than in the template, because two callers now render it
     * and only one of them is Twig.
     */
    public static function bodyHtml(array $doc): string
    {
        $html = Html::sanitize((string) ($doc['body_html'] ?? ''));

        if (($doc['slug'] ?? '') === 'privacy') {
            $html .= self::disclosureHtml();
            $html .= self::voiceHtml();
            $html .= self::thirdPartiesHtml();
            $html .= self::messagesHtml();
        }
        if (($doc['slug'] ?? '') === 'terms') {
            $html .= self::messagesConductHtml();
        }
        if (($doc['slug'] ?? '') === 'cookies') {
            $html .= self::cookiesHtml();
        }
        if (($doc['slug'] ?? '') === 'advertising') {
            $html .= self::advertisingHtml();
        }
        return $html;
    }

    /**
     * Every outside service that can receive somebody's data, generated from
     * {@see ThirdParties} — the payment gateways, SMS and email, the image host, the
     * calendar, the bot check, the speech service at an event door. Here rather than in
     * the template for the reason the AI section is: /privacy.txt and /privacy.md carry it.
     *
     * @param list<array<string,mixed>>|null $services injectable so the escaping can be
     *        tested with a hostile value
     */
    public static function thirdPartiesHtml(?array $services = null): string
    {
        $services ??= ThirdParties::services();
        if ($services === []) return '';
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        $h = [];
        $h[] = '<h2 id="services">Other services that handle your data</h2>';
        $h[] = '<p>Some things this platform does need another company&rsquo;s service: taking a '
             . 'payment, sending a text message, storing a photo. Each one below receives only what '
             . 'it needs for that job, and only at the moment described. This list is generated from '
             . 'the platform&rsquo;s own code, so a service cannot be added without appearing here.</p>';
        $h[] = '<ul>';
        foreach ($services as $s) {
            $see = (string) ($s['see'] ?? '');
            $more = $see === '' ? ''
                : ' <a href="' . ($see === 'cookies' ? '/cookies' : '#' . $e($see)) . '">More detail</a>.';
            $h[] = '<li><strong>' . $e((string) $s['name']) . '</strong> &mdash; ' . $e((string) $s['for'])
                 . '<br>What it receives: ' . $e((string) $s['gets'])
                 . '<br>When: ' . $e((string) $s['when']) . $more . '</li>';
        }
        $h[] = '</ul>';
        $h[] = '<p>Where each service keeps what it receives, and for how long, is set by its own '
             . 'terms rather than ours. If that matters to you, email '
             . '<a href="mailto:privacy@afrovanguard.org.ng">privacy@afrovanguard.org.ng</a> and we '
             . 'will tell you what we know.</p>';

        return implode("\n", $h);
    }

    /**
     * What an ad may not be, and the figures, generated from Services\Ads\AdRules: the same
     * list the builder makes an advertiser confirm and a reviewer refuses against, so the
     * published policy cannot drift from the rule that is running.
     */
    public static function advertisingHtml(): string
    {
        $R = \AfricaGates\Services\Ads\AdRules::class;
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $h = ['<h2>What an ad may not be</h2>', '<table><thead><tr><th>Not allowed</th><th>What that means</th></tr></thead><tbody>'];
        foreach ($R::STANDARDS as [$name, $what]) {
            $h[] = '<tr><td><strong>' . $e($name) . '</strong></td><td>' . $e($what) . '</td></tr>';
        }
        $h[] = '</tbody></table>';
        $beta = $R::inBeta();
        $names = static fn (array $keys): string => implode(' and ', array_map(static fn ($k) => $R::APPROVALS[$k][0], $keys));
        $h[] = '<h2>Approvals by kind of ad</h2>';
        $h[] = '<p>' . ($beta
            ? 'Ads are in beta. Until the beta ends these approvals are asked for and checked by the reviewer, but an ad without them is not refused for that reason alone. Once the beta ends, they are required.'
            : 'These approvals are required. An ad of these kinds without them is refused.') . '</p>';
        $h[] = '<table><thead><tr><th>Kind of ad</th><th>Covers</th><th>What it must carry</th></tr></thead><tbody>';
        foreach ($R::CATEGORIES as [$label, $covers, $needs]) {
            $h[] = '<tr><td><strong>' . $e($label) . '</strong></td><td>' . $e($covers) . '</td><td>'
                 . ($needs === [] ? 'ARCON approval where the law requires it' : $e($names($needs))) . '</td></tr>';
        }
        $h[] = '</tbody></table>';
        $places = implode(', ', array_map($e, array_values($R::PLACEMENTS)));
        $h[] = '<h2>The figures</h2><ul>'
             . '<li>Places ads may appear: ' . $places . '.</li>'
             . '<li>The free trial: one per account, up to ' . number_format($R::TRIAL_VIEWS) . ' views over '
             . $R::TRIAL_DAYS . ' days, from when it is approved.</li>'
             . '<li>One person sees the same ad at most ' . $R::FREQUENCY_CAP . ' times a day.</li>'
             . '<li>A campaign can be booked for up to ' . $R::MAX_DAYS . ' days.</li>'
             // How a price is set, from the constants the market runs on (AdMarket), so the
             // policy cannot describe a different rule from the one charging people.
             . (\AfricaGates\Services\Ads\AdMarket::dynamic()
                 ? '<li>Prices are set each day for each place: its starting price, moved by how often people act on ads there against the site average and by how much of the next ' . \AfricaGates\Services\Ads\AdMarket::HORIZON . ' days paid campaigns have booked, never below ' . (int) round(100 * \AfricaGates\Services\Ads\AdMarket::FLOOR) . '% or above ' . (int) round(100 * \AfricaGates\Services\Ads\AdMarket::CEIL) . '% of the starting price. Until a place has ' . number_format(\AfricaGates\Services\Ads\AdMarket::MIN_VIEWS) . ' views to measure, its price is its starting price. Everyone booking on the same day pays the same price, and a campaign keeps the price it was booked at.</li>'
                 : '<li>Prices are fixed per place, the same every day, and a campaign keeps the price it was booked at.</li>')
             . '<li>Paid campaigns are shown before free trials.</li>'
             . (\AfricaGates\Services\Ads\AdCheckout::vatBps() > 0
                 ? '<li>Prices do not include VAT. VAT at ' . rtrim(rtrim(number_format(\AfricaGates\Services\Ads\AdCheckout::vatBps() / 100, 2), '0'), '.') . '% is added at checkout, shown as its own line, and printed on the receipt.</li>'
                 : '')
             . '<li>The smallest budget is ₦' . number_format(\AfricaGates\Services\Ads\AdCheckout::MIN_BUDGET_NAIRA) . '. A paid campaign starts when it is both paid for and approved, and runs the days bought from then. What it does not spend goes back, with its VAT, when it ends or is cancelled.</li>'
             . '</ul><p>This section is generated from the rules the site runs, so it is always current.</p>';
        return implode("\n", $h);
    }

    /**
     * The automated-processing disclosure, generated from the capability registry.
     *
     * Was inline in `legal.twig`. It is here so the .txt and .md editions carry it
     * too — see the class docblock. Emits the same restricted tag set the sanitizer
     * allows, so it survives {@see Html::sanitize()} unchanged and needs no
     * exemption.
     */
    public static function disclosureHtml(?array $groups = null): string
    {
        // The parameter exists so the escaping can be tested with a hostile string.
        // When this was a Twig loop, autoescape was the seam and a test could inject
        // through the template variable; now the escaping is htmlspecialchars in this
        // method, so the injection point has to be here or that test can only assert
        // against whatever the real registry happens to contain today.
        $groups ??= AiPrivacy::disclosure();
        if ($groups === []) return '';

        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $h = [];

        $h[] = '<h2 id="automated-processing">Automated processing (AI)</h2>';
        $h[] = '<p>Some parts of this platform send text to a third-party language model to help '
             . 'with moderation, triage and optional writing suggestions. This section is generated '
             . 'from the platform&rsquo;s own configuration, so it always describes what the code '
             . 'actually does.</p>';
        $h[] = '<p><strong>Three things are true of every item below.</strong> A model&rsquo;s output '
             . 'is advisory: it never approves, rejects, ranks or decides anything on its own &mdash; '
             . 'a person makes every decision that affects a nomination. Contact details are replaced '
             . 'with placeholders such as <code>[email]</code> and <code>[phone]</code> before text is '
             . 'sent, where noted. And nominee email addresses and phone numbers collected on the '
             . 'nomination form are never sent to a model at all.</p>';
        $h[] = '<p>Names <em>are</em> sent, because a feature that cannot see who was nominated could '
             . 'not do its job. We would rather say so plainly than imply otherwise.</p>';

        foreach ($groups as $group) {
            // The label comes from AiPrivacy::providerLabel() so company names are
            // spelled the way the companies spell them — `|capitalize` once rendered
            // "openai" as "Openai" in a published legal notice.
            $h[] = '<h3>Sent to ' . $e((string) $group['label'])
                 . (($group['primary'] ?? false) ? '' : ' <small>(only when the primary provider is unavailable)</small>')
                 . '</h3>';
            $h[] = '<ul>';
            foreach ((array) ($group['capabilities'] ?? []) as $cap) {
                $line = '<li><strong>' . $e((string) ($cap['purpose'] ?? '')) . '</strong><br>'
                      . $e((string) ($cap['sends'] ?? ''));
                // Per FEATURE, not per provider. One provider can be the pin for one
                // feature and the standby for another — Google reads uploaded documents
                // because nothing else can, and also stands in for Groq elsewhere — so a
                // heading-level caveat would be wrong about half the list beneath it. The
                // note is only printed where the heading did not already say it.
                if (($group['primary'] ?? false) && !($cap['primary'] ?? true)) {
                    $line .= ' <em>This one only comes here when the usual provider is unavailable.</em>';
                }
                if (!($cap['minimised'] ?? false)) {
                    $line .= ' <em>Contact details in this request are not altered, because the '
                           . 'request is made by an administrator about data they already hold.</em>';
                }
                $h[] = $line . '</li>';
            }
            $h[] = '</ul>';
        }

        $h[] = '<p>' . (AiPrivacy::currentlyActive()
                ? 'These features are currently switched on.'
                : 'These features are currently switched off, so no text is being sent to any model '
                . 'right now.')
             . ' An administrator can disable any of them individually or all of them at once.</p>';
        $h[] = '<p>What we cannot yet tell you: how long each provider retains what it receives, and '
             . 'whether they use it to train their models. That is governed by the provider&rsquo;s own '
             . 'terms rather than ours, and we would rather leave this paragraph honest than fill it '
             . 'with an assurance we have not verified. If that matters to your decision to nominate, '
             . 'email <a href="mailto:privacy@afrovanguard.org.ng">privacy@afrovanguard.org.ng</a> and '
             . 'we will tell you what we know.</p>';

        return implode("\n", $h);
    }

    /**
     * What is actually set, and what each consent choice controls — generated from the
     * registry rather than written down.
     *
     * ── THE BUG THIS EXISTS BECAUSE OF ───────────────────────────────────────
     *
     * The authored cookie policy said, in bold, "We set ONE cookie" — there were three —
     * and "We run no analytics", while {@see VisitTracker} recorded every arrival's source,
     * campaign, landing page, device and country. Both sentences were true when they were
     * typed and outlived the code by a release. So the factual half of this page is not
     * wording: it is built from {@see \AfricaGates\Support\CookieRegistry} and
     * {@see CookiePrefs} on every render, and `CookieRegistryTest` holds the registry to
     * the code in both directions.
     *
     * Rebuilt on 3 Oct 2026 for the four-category consent model (GAPS Q11): the section now
     * opens with the four choices — what each controls, its state on this deployment, and
     * the exact names under it — because "which of these can I refuse, and what happens if
     * I do" is the question a reader arrives with. Every name printed in `<code>` is a
     * registry name and nothing else is; `LegalDocumentTest` compares the two sets.
     *
     * ── AND IT IS HERE, NOT IN THE TEMPLATE ──────────────────────────────────
     *
     * `/cookies.txt` and `/cookies.md` are real routes, and a downloaded policy that
     * silently omitted the list would be missing the one section somebody downloaded it for.
     *
     * @param list<array<string,mixed>>|null $cookies injectable so the escaping can be
     *        tested with a hostile value rather than with whatever the registry holds today
     */
    public static function cookiesHtml(?array $cookies = null, ?array $storage = null): string
    {
        $cookies ??= CookieRegistry::cookies();
        $storage ??= CookieRegistry::storage();

        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $code = static fn (string $n): string => '<code>' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . '</code>';
        $names = [];
        foreach (CookieRegistry::categories() as $c) $names[$c['key']] = $c['name'];

        $h = [];

        $h[] = '<h2 id="what-each-choice-controls">What each choice controls</h2>';
        $h[] = '<p>This section is generated from the platform&rsquo;s own configuration every '
             . 'time the page is drawn, so it describes what the code actually does rather than '
             . 'what somebody wrote down when it was last reviewed.</p>';
        $h[] = '<p>Everything below belongs to one of four categories. Essential is always on; '
             . 'the other three are yours to allow or refuse, in the cookie notice or with the '
             . 'choices on this page. Whichever it is, you can say no, and you can change your '
             . 'mind at any time. If your browser '
             . 'sends Global Privacy Control or Do Not Track, we treat that as a no to all three, '
             . 'and we honour it even over a yes you gave us here &mdash; the specification would '
             . 'let us do the opposite, and we would rather not.</p>';

        foreach (CookieRegistry::categories() as $c) {
            $key = $c['key'];
            $in  = array_values(array_filter(
                array_merge(
                    array_map(static fn (array $x): array => ['name' => (string) ($x['name'] ?? ''), 'category' => (string) ($x['category'] ?? '')], $cookies),
                    array_map(static fn (array $x): array => ['name' => (string) ($x['key'] ?? ''), 'category' => (string) ($x['category'] ?? '')], $storage)
                ),
                static fn (array $x): bool => $x['category'] === $key
            ));

            if ($key === CookiePrefs::ESSENTIAL) {
                $state = 'Always on.';
                $why   = 'It cannot be refused: without it nothing here works, and one of these is the record of your answers.';
            } elseif (!CookiePrefs::offered($key)) {
                $state = $key === CookiePrefs::ANALYTICS ? 'Switched off for everyone at the moment.' : 'Not used.';
                $why   = $key === CookiePrefs::ANALYTICS
                       ? 'An administrator has turned the counting off, so there is nothing to allow or refuse until it is turned back on.'
                       : 'Nothing on this site does this, so there is nothing to switch on. It is listed because it is one of the four choices, and described rather than given a use.';
            } elseif ($key === CookiePrefs::ANALYTICS) {
                $state = CookiePrefs::mode() === CookiePrefs::MODE_CONSENT
                       ? 'Off until you allow it.'
                       : 'On unless you say no.';
                $why   = CookiePrefs::mode() === CookiePrefs::MODE_CONSENT
                       ? 'We ask first, and nothing is counted until you agree.'
                       : 'It stores nothing on your device, which is why it is not asked for first; you can refuse it at any time.';
            } else {
                $state = 'Off until you allow it.';
                $why   = 'Refused, your language and display settings still work, until you close your browser.';
            }

            // Analytics' sentence above already says it stores nothing; said twice, it reads
            // as a template rather than a policy.
            $covers = $in === []
                ? ($key === CookiePrefs::ANALYTICS ? '' : 'Nothing is stored under it.')
                : 'It covers ' . implode(', ', array_map(static fn (array $x): string => $code($x['name']), $in)) . '.';

            $h[] = '<h3>' . $e($c['name']) . '</h3>';
            $h[] = '<p>' . $e($c['desc']) . '</p>';
            $h[] = '<p><strong>' . $e($state) . '</strong> ' . $e($why) . ($covers !== '' ? ' ' . $covers : '') . '</p>';
        }

        $h[] = '<h2 id="what-is-set">What is set, right now</h2>';

        if ($cookies !== []) {
            $h[] = '<table>';
            $h[] = '<thead><tr><th>Name</th><th>Why</th><th>How long</th><th>Choice</th></tr></thead>';
            $h[] = '<tbody>';
            foreach ($cookies as $c) {
                $word = $names[(string) ($c['category'] ?? '')] ?? 'Essential';
                // `data-label` so the table can become a stack of records on a phone rather
                // than a four-column scroll: the `why` column is a paragraph.
                $h[] = '<tr>'
                     . '<td data-label="Name">' . $code((string) ($c['name'] ?? '')) . '</td>'
                     . '<td data-label="Why">' . $e((string) ($c['purpose'] ?? '')) . '</td>'
                     . '<td data-label="How long">' . $e((string) ($c['lifetime'] ?? '')) . '</td>'
                     . '<td data-label="Choice">' . $e($word) . '</td></tr>';
            }
            $h[] = '</tbody></table>';
        }

        $h[] = '<p>All of them are ours, marked SameSite=Lax, and Secure on an encrypted '
             . 'connection. All of them are HttpOnly, which means scripts on the page cannot '
             . 'read them.</p>';

        $retired = CookieRegistry::retired();
        if ($retired !== []) {
            $h[] = '<p><strong>No longer set:</strong></p>';
            $h[] = '<ul>';
            foreach ($retired as $r) {
                $h[] = '<li>' . $code((string) $r['name']) . ' &mdash; ' . $e((string) $r['purpose']) . '</li>';
            }
            $h[] = '</ul>';
        }

        if ($storage !== []) {
            $where = [
                'local'            => 'kept on this device until you clear it',
                'session'          => 'kept only until you close the tab',
                'local-or-session' => 'kept on this device between visits if you allow Preferences, otherwise until you close the tab',
            ];
            $h[] = '<h2 id="browser-storage">Things kept in your browser, which are not cookies</h2>';
            $h[] = '<p>Some pages remember small things using your browser&rsquo;s own storage. It '
                 . 'never leaves your device, and it is never sent to us:</p>';
            $h[] = '<ul>';
            foreach ($storage as $s) {
                $h[] = '<li>' . $code((string) ($s['key'] ?? '')) . ' &mdash; '
                     . $e((string) ($s['purpose'] ?? '')) . ' <em>'
                     . $e(($names[(string) ($s['category'] ?? '')] ?? 'Essential') . '; '
                          . ($where[(string) ($s['where'] ?? '')] ?? 'kept on this device')) . '.</em></li>';
            }
            $h[] = '</ul>';
            $h[] = '<p>Clearing your browser&rsquo;s site data removes all of it. Nothing important '
                 . 'depends on it.</p>';
        }

        $h[] = self::arrivalsHtml();

        return implode("\n", $h);
    }

    /**
     * The counting, described as it is configured — including when it is switched off.
     *
     * Split out of {@see cookiesHtml()} because it answers a different question. The table
     * says what is STORED on the device; this says what is OBSERVED about the visit, and
     * those are not the same thing — the counting stores nothing extra, which is precisely
     * why saying "we set one cookie" was never a defence of anything.
     */
    private static function arrivalsHtml(): string
    {
        $h = [];
        $h[] = '<h2 id="counting-arrivals">Counting arrivals</h2>';

        if (!VisitTracker::enabled()) {
            $h[] = '<p>We are <strong>not counting arrivals at all</strong> at the moment. An '
                 . 'administrator has switched it off, and nothing on this site is recording '
                 . 'where visitors came from. The rest of this section describes what would be '
                 . 'recorded if it were switched back on.</p>';
        }

        $h[] = '<p>We keep <strong>one row for each visit</strong> &mdash; not one per page you '
             . 'open &mdash; so that whoever shared a link can find out whether it worked. A visit '
             . 'ends after ' . intdiv(VisitTracker::IDLE_SECONDS, 60) . ' minutes without a new page. It '
             . 'records where you came from (a campaign tag, or the site that linked here), the '
             . 'page you landed on, how many pages you opened, roughly what kind of device it was, '
             . 'whether you had visited before, and whether the visit led to a vote, a nomination or '
             . 'a ticket.</p>';
        $h[] = '<p><strong>It is ours alone.</strong> It stores nothing new on your device &mdash; '
             . 'it uses the session cookie in the table above, which is already there &mdash; and '
             . 'it reports your visit to nobody.</p>';
        // Generated from the setting, both ways: this sentence once said "There is no Google
        // Analytics here" in bold, and the day an operator turned it on that would have been
        // the /cookies fault again (CLAUDE.md, "A legal page that states a fact").
        if (GoogleAnalytics::enabled()) {
            $h[] = '<p><strong>Google Analytics.</strong> We also use Google Analytics to measure '
                 . 'visits, but <strong>only if you say yes to Analytics</strong>: never by default, '
                 . 'never when your browser sends Global Privacy Control or Do Not Track. With your '
                 . 'yes, Google sets the two cookies in the table above and receives your IP address, '
                 . 'your browser&rsquo;s description and the pages you open. We send it the page '
                 . 'address with passes and sign-in links removed, and the linking site&rsquo;s name '
                 . 'only. Google signals and ad personalisation are switched off, so it is not used '
                 . 'for advertising. Google processes this under its own '
                 . '<a href="https://policies.google.com/privacy" rel="noopener noreferrer">privacy '
                 . 'policy</a>. Saying no later deletes the cookies and stops it.</p>';
        } else {
            $h[] = '<p><strong>No third parties.</strong> There is no Google Analytics here, no '
                 . 'advertising pixel and no third-party tag of any kind: nothing on this site '
                 . 'reports your visit to another company.</p>';
        }
        // Ads arrived on 27 Oct 2026, and this page and the notice both said "no ads". The
        // promise that stays true is narrower and is the one stated: not based on you.
        $h[] = '<p><strong>Ads.</strong> Some pages carry one ad, labelled Sponsored. It is '
             . 'chosen by the page alone, never by anything you did here, and it is the same '
             . 'whether or not you allow Analytics. '
             . 'So one ad is not shown to you more than '
             . \AfricaGates\Services\Ads\AdRules::FREQUENCY_CAP . ' times a day, your session counts '
             . 'how often you have seen it; nothing new is stored on your device. Views and clicks '
             . 'are counted as totals for the advertiser and say nothing about who you are. If you '
             . 'hide or report an ad, your session remembers it so you are not shown it again.</p>';
        // The secret really is one now (VisitTracker::salt()): random, replaced daily. It was
        // the date until 28 Oct 2026, which this sentence promised it was not.
        $h[] = '<p><strong>What is never kept:</strong> your IP address and your '
             . 'browser&rsquo;s identification string (only a scrambled code made from them with '
             . 'a random secret that is replaced every day and then thrown away, so the same '
             . 'visitor cannot be followed from one day to the next, not even by us), the full '
             . 'address of the page that linked here (the site name only, because a full address '
             . 'carries search terms), and the query string of the page you landed on (links here '
             . 'carry passes and sign-in tokens). Your country is recorded only when the network in '
             . 'front of us has already worked it out; we never look it up.</p>';
        $h[] = '<p>Arrivals are deleted after ' . (int) VisitTracker::keepDays() . ' days.</p>';

        if (CookiePrefs::mode() === CookiePrefs::MODE_CONSENT) {
            $h[] = '<p><strong>We ask first.</strong> Nothing is counted until you allow '
                 . 'Analytics in the cookie notice or on this page.</p>';
        } else {
            $h[] = '<p><strong>We count unless you say no.</strong> The cookie notice says so '
                 . 'before you answer it, and refusing Analytics there or on this page stops it '
                 . 'at once. It is not asked for first because it stores nothing on your device: '
                 . 'it is first-party, it reaches no one else, it holds no identifier that '
                 . 'survives the day, and it is reported only as totals.</p>';
        }

        return implode("\n", $h);
    }

    /**
     * Private messages and the WhatsApp button, in the privacy notice.
     *
     * Generated rather than typed into the editable body for the reason every other section
     * here is: the facts it states — the cipher, the limits, who may read a message and when
     * — live in code ({@see \AfricaGates\Support\MessageCipher}, {@see \AfricaGates\Services\Social\Messages}),
     * and prose that restates code goes stale the day the code moves. It also has to say the
     * uncomfortable half plainly: this is encryption AT REST, not end to end, because a
     * moderator must be able to read a reported conversation. A notice that said "encrypted"
     * and stopped would be true and would mislead everybody who read it.
     */
    public static function messagesHtml(): string
    {
        $M = \AfricaGates\Services\Social\Messages::class;
        $alg = htmlspecialchars(\AfricaGates\Support\MessageCipher::ALGORITHM, ENT_QUOTES, 'UTF-8');
        $h = [];
        $h[] = '<h2 id="messages">Private messages</h2>';
        // The short version first. Most readers stop after the first paragraph of a section,
        // so the paragraph they read has to carry the one fact that matters most.
        $h[] = '<p><strong>In short:</strong> your messages are encrypted when we store them, but we hold the '
             . 'key. That lets us keep the service safe: a moderator can read a conversation that somebody '
             . 'reports. Nobody at Africa GATES reads private messages for any other reason.</p>';

        $h[] = '<h3>What we keep</h3>';
        $h[] = '<ul>'
             . '<li>The messages themselves, and when each one was sent and read.</li>'
             . '<li>Which two accounts are in the conversation.</li>'
             . '<li>Any block or report either of you makes.</li>'
             . '</ul>';
        $h[] = '<p>Sending a message does not share your email address or phone number with the other person.</p>';

        $h[] = '<h3>How your messages are protected</h3>';
        $h[] = '<p>Each message is encrypted with ' . $alg . ' before it is saved. Anyone who got hold of a '
             . 'copy of our database or a backup would see scrambled text, and a message that had been altered '
             . 'would be detected rather than shown.</p>';
        $h[] = '<p>This is <strong>not end-to-end encryption</strong>. In an end-to-end service only the people '
             . 'in a conversation can ever read it, so nobody can step in when something goes wrong. Some of the '
             . 'people on Africa GATES are young, and we have chosen to be able to act on a report. If you need a '
             . 'conversation that no one else could ever read, please use a service built for that.</p>';

        $h[] = '<h3>When a message is opened</h3>';
        $h[] = '<p>Our systems open a message only to:</p>';
        $h[] = '<ol>'
             . '<li><strong>Show it to the two of you.</strong></li>'
             . '<li><strong>Check it for scams as it is sent.</strong> This check runs on our own server. It does '
             . 'not send your message to any other company, including AI services. It blocks a message only when '
             . 'it is plainly a scam, such as a known scam phrase together with a link. Anything less certain is '
             . 'delivered as normal and passed to a person to look at.</li>'
             . '<li><strong>Let a moderator review a conversation</strong> that one of you reported, or that the '
             . 'scam check flagged. The moderator sees that conversation&rsquo;s recent messages and nothing else. '
             . 'Every decision they make is recorded.</li>'
             . '<li><strong>Meet a legal obligation</strong>, where the law requires us to share it.</li>'
             . '</ol>';

        $h[] = '<h3>Who can message you</h3>';
        $h[] = '<p>Only members who can see your public page. A first message from somebody new arrives as a '
             . '<em>request</em>. They are not told whether you have read it, and they cannot send a second message '
             . 'until you reply or accept. In your settings you can stop new people from messaging you. You can '
             . 'also block anyone, or report a conversation, which blocks them too.</p>';
        $h[] = '<p>To limit spam, each member can start up to ' . (int) $M::NEW_PER_DAY . ' new conversations a '
             . 'day and send up to ' . (int) $M::PER_HOUR . ' messages an hour. A single message can be up to '
             . number_format((int) $M::MAX_LEN) . ' characters long.</p>';

        $h[] = '<h3>How long we keep them</h3>';
        // There is no self-service account deletion on this platform yet, so this says what a
        // person can actually do today rather than describing a button that does not exist.
        $h[] = '<p>We keep messages for as long as your account exists. To have the messages you sent deleted, '
             . 'or to close your account, email <a href="mailto:privacy@afrovanguard.org.ng">'
             . 'privacy@afrovanguard.org.ng</a>. The other person keeps the messages they sent to you. A reported '
             . 'conversation is kept for as long as we need it to deal with the report.</p>';

        $h[] = '<h3 id="whatsapp">Your WhatsApp number</h3>';
        $h[] = '<p>You can add a WhatsApp number to your account. It stays <strong>private</strong> unless you '
             . 'turn on the WhatsApp button for your public page.</p>';
        $h[] = '<p>When the button is on, anyone who taps it opens WhatsApp with your number and a greeting ready '
             . 'to send. The greeting is the one you wrote, or ours if you did not write one. From that point the '
             . 'conversation takes place on WhatsApp and is covered by WhatsApp&rsquo;s terms, not ours. We cannot '
             . 'see, moderate or recover anything said there.</p>';
        $h[] = '<p>You can turn the button off at any time and it disappears from your page straight away. Anyone '
             . 'who already has your number will still have it.</p>';
        return implode("\n", $h);
    }

    /** The conduct rules for private messages, in the terms. Same reasoning as above. */
    public static function messagesConductHtml(): string
    {
        $h = [];
        $h[] = '<h2 id="messages">Private messages</h2>';
        $h[] = '<p>Private messages are for genuine contact with the people and work on Africa GATES. When you use '
             . 'them, you agree not to:</p>';
        $h[] = '<ul>'
             . '<li>harass, threaten, pressure or bully anyone;</li>'
             . '<li>ask anyone for money, bank details, codes or passwords;</li>'
             . '<li>send scams, chain messages or advertising that nobody asked for;</li>'
             . '<li>contact a young person in a way their parent or guardian would not expect.</li>'
             . '</ul>';
        $h[] = '<h3>How messages are moderated</h3>';
        $h[] = '<p>If a conversation is reported, or our scam check flags it, a moderator reads it. Depending on '
             . 'what they find, the moderator can close the report or stop the sender from messaging anyone. '
             . 'Where someone&rsquo;s safety is at risk, we may also pass the conversation to the authorities. '
             . 'A message our scam check blocks is not delivered.</p>';
        $h[] = '<p>Our <a href="/privacy#messages">privacy policy</a> explains how messages are stored and who '
             . 'can read them.</p>';
        return implode("\n", $h);
    }

    /**
     * The voice section of the privacy notice.
     *
     * Its own heading rather than a bullet under the model providers, because it is the only
     * place on this platform where a recording of somebody's VOICE leaves the server, and
     * burying that under "automated processing (AI)" would be technically complete and
     * practically misleading. Somebody deciding whether to press a microphone button is owed
     * the answer in a place they will find it.
     *
     * @param array<string,mixed>|null $group
     */
    public static function voiceHtml(?array $group = null, ?bool $active = null): string
    {
        // Both parameters exist so the escaping and the on/off wording can be tested with a
        // hostile string and with both states, without depending on whatever key happens to
        // be configured on the machine running the suite.
        $group  = $group ?? AiPrivacy::voiceDisclosure();
        $active = $active ?? AiPrivacy::voiceActive();

        $caps = (array) ($group['capabilities'] ?? []);
        if ($caps === []) return '';

        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $h = [];

        $h[] = '<h2 id="voice">If you speak your answers instead of typing them</h2>';
        $h[] = '<p>A nominee describing their own work can have each question <strong>read out '
             . 'loud</strong>, and can <strong>answer by talking</strong> rather than typing. That is '
             . 'there because a keyboard on a phone is a real barrier for some of the people these '
             . 'awards exist to find, and losing a nomination to a barrier of ours would be our '
             . 'failure and not theirs. It is entirely optional: the same questions can be typed, '
             . 'and nothing is treated differently for having been spoken.</p>';
        $h[] = '<p>To do it, ' . $e((string) ($group['label'] ?? '')) . ' is used as the speech '
             . 'service, and this is what they receive:</p>';
        $h[] = '<ul>';
        foreach ($caps as $cap) {
            $h[] = '<li><strong>' . $e((string) ($cap['purpose'] ?? '')) . '</strong><br>'
                 . $e((string) ($cap['sends'] ?? '')) . '</li>';
        }
        $h[] = '</ul>';
        $h[] = '<p><strong>The words that end up in your submission are yours.</strong> A '
             . 'transcription is put on your screen, not into your answer &mdash; you read it, correct '
             . 'anything it misheard, and press send yourself, so the sentences a judging panel reads '
             . 'as yours are ones you approved.</p>';
        // Two different answers to "do you keep it", and printing only one of them would make
        // the other a lie. The distinction is the whole point of saying anything here.
        $h[] = '<p><strong>Whether the recording is kept depends on which recording it is.</strong> '
             . 'An <em>answer</em> you speak is passed straight from your request to the speech '
             . 'service and is never written to our server &mdash; there is no file of it here to '
             . 'lose, leak or hand to anybody. The short <em>introduction</em> you may choose to '
             . 'record of yourself is different: that recording IS the thing the judges are meant to '
             . 'hear, so we keep it. It is stored on our own server rather than at a public web '
             . 'address, you can delete it or record it again at any point before you send your '
             . 'questionnaire, and it reaches a panel only after you have agreed that they may hear '
             . 'it.</p>';
        $h[] = '<p>' . ($active
                ? 'Spoken questions and answers are currently switched on.'
                : 'Spoken questions and answers are currently switched off, so no audio and no '
                . 'question text is being sent to any speech service right now.')
             . ' Turning this off is a single setting, and the questionnaire works exactly the same '
             . 'way without it.</p>';
        $h[] = '<p>As with the model providers above, how long the speech service retains what it '
             . 'receives is governed by their terms rather than ours. Email '
             . '<a href="mailto:privacy@afrovanguard.org.ng">privacy@afrovanguard.org.ng</a> and we '
             . 'will tell you what we know rather than what sounds reassuring.</p>';

        return implode("\n", $h);
    }

    /**
     * The effective date, as an ISO string.
     *
     * From `updated_at`, never from `updated_label`: the label is free text an
     * administrator typed and may not parse, and a citation with an unparseable date
     * is worse than one with a plain date.
     */
    public static function effectiveDate(array $doc): string
    {
        $ts = strtotime((string) ($doc['updated_at'] ?? ''));
        return date('Y-m-d', $ts ?: time());
    }

    /**
     * Anchor every <h2> and collect the contents, in ONE pass.
     *
     * ── WHY ONE PASS AND NOT TWO METHODS ────────────────────────────────────
     *
     * The first version had `outline()` compute ids and `bodyWithAnchors()` compute
     * them again, and they disagreed on the very first document that contained a
     * heading with an id already on it: the contents linked to
     * `#automated-processing-ai` while the body carried `#automated-processing`, so
     * the one generated section in the whole policy had a dead contents entry.
     *
     * Two functions deriving the same identifier from the same string is a drift
     * waiting to happen. So the body and the outline come out of one walk, and the
     * two public methods below are views on it.
     *
     * @return array{body:string, outline:list<array{id:string,title:string}>}
     */
    private static function walk(array $doc): array
    {
        $seen    = [];
        $outline = [];

        $body = (string) preg_replace_callback(
            '#<h2\b([^>]*)>(.*?)</h2>#is',
            static function (array $m) use (&$seen, &$outline): string {
                $attrs = $m[1];
                $title = DocText::inline($m[2]);
                if ($title === '') return $m[0];

                // An id already on the heading wins, and one is: the generated AI
                // disclosure writes its own `id="automated-processing"` and is appended
                // AFTER Html::sanitize() (which strips id attributes from authored
                // markup, so an author cannot set one). Recomputing over the top of it
                // would break every existing link to that section.
                if (preg_match('/\bid\s*=\s*["\']([^"\']+)["\']/i', $attrs, $has)) {
                    $id = $has[1];
                    $seen[$id] = true;
                    $outline[] = ['id' => $id, 'title' => $title];
                    return $m[0];
                }

                $id = self::anchor($title, $seen);
                $outline[] = ['id' => $id, 'title' => $title];
                return '<h2' . $attrs . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">'
                     . $m[2] . '</h2>';
            },
            self::bodyHtml($doc)
        );

        return ['body' => $body, 'outline' => $outline];
    }

    /** Contents entries, derived from the <h2>s the body actually carries. */
    public static function outline(array $doc): array
    {
        return self::walk($doc)['outline'];
    }

    /** The body, with an id on every <h2> so the contents can link to it. */
    public static function bodyWithAnchors(array $doc): string
    {
        return self::walk($doc)['body'];
    }

    /**
     * The body cut at its <h2>s, for the page's numbered sections (DocPage.dc.html).
     *
     * A view on the same {@see walk()} as the outline and the anchored body, so a section's
     * id is the contents entry's id by construction. The authored body is free HTML, so
     * whatever precedes the first heading comes back as `lead` and is drawn unnumbered —
     * dropping it would lose a paragraph an operator wrote, and numbering it would give the
     * contents a section with no title.
     *
     * @return array{lead:string, sections:list<array{id:string,title:string,html:string}>}
     */
    public static function sections(array $doc): array
    {
        $w     = self::walk($doc);
        $parts = preg_split('#(?=<h2\b)#i', $w['body']) ?: [];
        $lead  = '';
        $out   = [];
        $i     = 0;

        foreach ($parts as $part) {
            if (!preg_match('#^<h2\b[^>]*>(.*?)</h2>#is', $part, $m)) {
                $lead .= $part;
                continue;
            }
            // The outline came out of the same walk in the same order, so the n-th heading
            // here IS the n-th entry there; a heading the walk skipped (empty text) stays
            // with the section before it rather than inventing an untitled one.
            $o = $w['outline'][$i] ?? null;
            if ($o === null || trim(DocText::inline($m[1])) === '') {
                if ($out === []) { $lead .= $part; } else { $out[count($out) - 1]['html'] .= $part; }
                continue;
            }
            $out[] = ['id' => $o['id'], 'title' => $o['title'],
                      'html' => (string) substr($part, strlen($m[0]))];
            $i++;
        }

        return ['lead' => trim($lead), 'sections' => $out];
    }

    /**
     * Who answers questions about this document. The two addresses the seeded policies
     * already publish in their own bodies, so the page's footer cannot name a third.
     */
    public static function contact(array $doc): string
    {
        return in_array((string) ($doc['slug'] ?? ''), ['privacy', 'cookies'], true)
            ? 'privacy@afrovanguard.org.ng'
            : 'legal@afrovanguard.org.ng';
    }

    /**
     * Reading time from the words the reader is actually given — the generated sections
     * included — at the 210 wpm {@see CommunityVotingPhilosophy::readMinutes()} uses, so two
     * documents filed side by side are timed the same way.
     */
    public static function readMinutes(array $doc): int
    {
        return max(1, (int) ceil(str_word_count(DocText::toText(self::bodyHtml($doc))) / 210));
    }

    /**
     * A heading's anchor.
     *
     * {@see Slug::make()} rather than a local `[^a-z0-9]+` replacement, because that
     * expression DELETES accented letters instead of folding them: a heading like
     * "Frais et rémunération" would have become `frais-et-r-mun-ration`. Slug folds
     * first, and SlugTest fails the build on any file that reintroduces the ASCII
     * version — which is how this was caught here.
     *
     * @param array<string,bool> $seen mutated, so repeated headings get -2, -3…
     */
    private static function anchor(string $title, array &$seen): string
    {
        $base = Slug::make($title, 60);
        if ($base === '') $base = 'section';
        $id = $base;
        $n  = 1;
        while (isset($seen[$id])) { $n++; $id = $base . '-' . $n; }
        $seen[$id] = true;
        return $id;
    }

    /** @return list<array{id:string, label:string, text:string}> */
    public static function citations(array $doc, string $url, ?string $accessed = null): array
    {
        $date = self::effectiveDate($doc);

        return Citation::formats([
            'title'     => (string) ($doc['title'] ?? 'Legal document'),
            'author'    => self::AUTHOR,
            'publisher' => self::PUBLISHER,
            // The effective date IS the version for a policy — see the class docblock.
            'version'   => $date,
            'published' => $date,
            'updated'   => $date,
            'url'       => $url,
            'accessed'  => $accessed ?? date('Y-m-d'),
            'key'       => (string) ($doc['slug'] ?? 'legal'),
        ]);
    }

    public static function fileStem(array $doc): string
    {
        $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower((string) ($doc['slug'] ?? 'document'))) ?? 'document';
        return 'africa-gates-' . trim($slug, '-') . '-' . self::effectiveDate($doc);
    }

    /** The .txt edition: a header, the body, and how to cite it. */
    public static function plainText(array $doc, string $url, ?string $accessed = null): string
    {
        $title = (string) ($doc['title'] ?? 'Legal document');
        $out   = [];
        $out[] = mb_strtoupper($title);
        $out[] = str_repeat('=', 78);
        $out[] = self::PUBLISHER;
        $out[] = 'Effective ' . self::effectiveDate($doc)
               . (($doc['updated_label'] ?? '') !== '' ? ' (' . $doc['updated_label'] . ')' : '');
        $out[] = $url;
        $out[] = '';
        $out[] = DocText::toText(self::bodyHtml($doc));
        $out[] = str_repeat('=', 78);
        $out[] = 'HOW TO CITE';
        $out[] = '';
        foreach (self::citations($doc, $url, $accessed) as $c) {
            $out[] = $c['label'] . ':';
            $out[] = wordwrap($c['text'], 78, "\n", false);
            $out[] = '';
        }
        $out[] = 'An initiative of Afrovanguard, Lagos, Nigeria, and governed by the laws of the';
        $out[] = 'Federal Republic of Nigeria. Provided for transparency — this document does not';
        $out[] = 'constitute legal advice.';

        return rtrim(implode("\n", $out)) . "\n";
    }

    /** The .md edition. */
    public static function markdown(array $doc, string $url, ?string $accessed = null): string
    {
        $title = (string) ($doc['title'] ?? 'Legal document');
        $date  = self::effectiveDate($doc);
        $out   = [];
        $out[] = '# ' . $title;
        $out[] = '';
        $out[] = '| | |';
        $out[] = '|---|---|';
        $out[] = '| Publisher | ' . self::PUBLISHER . ' |';
        $out[] = '| Effective | ' . $date . ' |';
        $out[] = '| Canonical URL | <' . $url . '> |';
        $out[] = '';
        $out[] = DocText::toMarkdown(self::bodyHtml($doc));
        $out[] = '---';
        $out[] = '';
        $out[] = '## How to cite';
        $out[] = '';
        foreach (self::citations($doc, $url, $accessed) as $c) {
            $out[] = '**' . $c['label'] . '**';
            $out[] = '';
            $out[] = $c['id'] === 'bibtex' ? "```bibtex\n" . $c['text'] . "\n```" : $c['text'];
            $out[] = '';
        }
        $out[] = '---';
        $out[] = '';
        $out[] = '_An initiative of Afrovanguard, Lagos, Nigeria, and governed by the laws of the '
               . 'Federal Republic of Nigeria. Provided for transparency — this document does not '
               . 'constitute legal advice._';

        return rtrim(implode("\n", $out)) . "\n";
    }
}
