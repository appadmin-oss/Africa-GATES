<?php
/**
 * The settings pop-up is retired (owner, 27 Nov 2026): every pop-up card is written at
 * /admin/announcements and chosen by Announcements\Picker. A message that was switched on in
 * settings is adopted ONCE as a PAUSED card there (Announcements::adoptLegacyPopup()), so
 * nothing anybody wrote is dropped and staff choose whether to run it. The settings rows are
 * left where they are (the banner beside them still reads its own); the switch is turned off
 * and `announce_popup_adopted` marks it done. Idempotent. NEVER exit/die.
 */
require __DIR__ . '/../bootstrap.php';
\AfricaGates\Support\Clock::boot();

$id = \AfricaGates\Services\Announcements\Announcements::adoptLegacyPopup();
echo $id > 0 ? "  + the settings pop-up adopted as paused announcement #$id\n" : "  = no settings pop-up to adopt\n";
echo "retire settings popup OK\n";
