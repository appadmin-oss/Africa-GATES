<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Views\Twig;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use AfricaGates\Admin\Services\{AuditService, UploadService};
use AfricaGates\Support\OptionalColumn;
use AfricaGates\Support\Swatch;

/** Admin CRUD for shop products (gates_products). Prices are whole naira. */
class ProductsController
{
    public const CATEGORIES = ['Apparel', 'Accessories', 'Home', 'Keepsakes'];
    public const TAGS       = ['Bestseller', 'New', 'Limited'];
    /** Canonical delivery regions (Nigerian geopolitical zones). No selection = nationwide. */
    public const REGIONS    = ['North Central', 'North East', 'North West', 'South East', 'South South', 'South West'];

    public function __construct(
        private readonly Twig          $view,
        private readonly AuditService  $audit,
        private readonly UploadService $uploads,
        // Optional in the signature and NOT optional in practice: restocking something without
        // it changes a number and tells the people who asked to be told nothing at all.
        private readonly ?\AfricaGates\Services\OtpService $mailer = null,
    ) {}

    /** What the list can be filtered to. An unknown value falls back to `all`. */
    public const SHOW = ['all' => 'Everything not archived', 'active' => 'On sale', 'hidden' => 'Hidden',
                         'low' => 'Low or out of stock', 'archived' => 'Archived'];

    /**
     * The catalogue, searchable and filtered (shop upgrade phase 7). It was one unfiltered list,
     * so a shop with sixty products and their retired versions was a scroll. Filters run in SQL,
     * above any cap; `low` reads the stock module's one definition of low (ShopStock).
     */
    public function index(Request $req, Response $res): Response
    {
        $q    = $req->getQueryParams();
        $find = mb_substr(trim((string) ($q['q'] ?? '')), 0, 80);
        $show = isset(self::SHOW[$q['show'] ?? '']) ? (string) $q['show'] : 'all';
        $cat  = in_array($q['category'] ?? '', self::CATEGORIES, true) ? (string) $q['category'] : '';
        $hasArchive = \AfricaGates\Support\SchemaHas::column('gates_products', 'archived_at');

        $rows = DB::table('gates_products');
        if ($find !== '') {
            $like = \AfricaGates\Support\Like::contains($find);
            $rows->where(static function ($w) use ($like): void {
                $w->whereRaw(\AfricaGates\Support\Like::clause('name'), [$like])
                  ->orWhereRaw(\AfricaGates\Support\Like::clause('slug'), [$like]);
            });
        }
        if ($cat !== '') $rows->where('category', $cat);
        if ($hasArchive) {
            $show === 'archived' ? $rows->whereNotNull('archived_at') : $rows->whereNull('archived_at');
        }
        if ($show === 'active') $rows->where('is_active', 1);
        if ($show === 'hidden') $rows->where('is_active', 0);
        if ($show === 'low') {
            $low = array_unique(array_column(\AfricaGates\Services\ShopStock::low(), 'product_id'));
            $rows->whereIn('id', $low !== [] ? $low : [0]);
        }
        $list = $rows->orderBy('sort_order')->orderByDesc('id')->get()->map(fn($r) => (array)$r)->all();

        return $this->view->render($res, 'admin/products/index.twig', [
            'page_title' => 'Products — Admin',
            'admin_page' => 'products',
            'rows'       => $list,
            'q'          => $find,
            'show'       => $show,
            'shows'      => self::SHOW,
            'category'   => $cat,
            'categories' => self::CATEGORIES,
            'has_archive'=> $hasArchive,
        ]);
    }

    /** Has anybody ordered this product? (Its slug inside any order's lines.) */
    private static function ordered(string $slug): bool
    {
        if ($slug === '') return false;
        $like = \AfricaGates\Support\Like::contains('"slug":"' . $slug . '"');
        return DB::table('gates_orders')->whereRaw(\AfricaGates\Support\Like::clause('items_json'), [$like])->exists();
    }

    /** Retire a product: off the shop, out of the stock lists, every order still pointing at it. */
    public function archive(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $restore = (string) (((array) $req->getParsedBody())['restore'] ?? '') === '1';
        $p = DB::table('gates_products')->where('id', $id)->first();
        if (!$p || !\AfricaGates\Support\SchemaHas::column('gates_products', 'archived_at')) {
            $_SESSION['flash_error'] = $p ? 'Archiving needs the latest database update — run /__setup/migrate.' : 'That product could not be found.';
            return $res->withHeader('Location', '/admin/products')->withStatus(302);
        }
        DB::table('gates_products')->where('id', $id)->update($restore
            ? ['archived_at' => null]
            : ['archived_at' => Carbon::now()->toDateTimeString(), 'is_active' => 0]);
        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), $restore ? 'product.unarchive' : 'product.archive', 'product', $id);
        $_SESSION['flash_ok'] = $restore
            ? (string) $p->name . ' is back in the catalogue, hidden — switch it on when it is ready to sell.'
            : (string) $p->name . ' archived. It is off the shop and out of the stock lists; its orders still point at it.';
        return $res->withHeader('Location', '/admin/products' . ($restore ? '' : '?show=archived'))->withStatus(302);
    }

    /**
     * A copy to start the next one from — next season's shirt. Hidden, uncounted (stock is a
     * fact about the shelf, not something a copy inherits), with its options and gallery.
     */
    public function duplicate(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $p = DB::table('gates_products')->where('id', $id)->first();
        if (!$p) {
            $_SESSION['flash_error'] = 'That product could not be found.';
            return $res->withHeader('Location', '/admin/products')->withStatus(302);
        }
        $row = (array) $p;
        unset($row['id']);
        $row['name'] = mb_substr('Copy of ' . (string) $p->name, 0, 200);
        $row['slug'] = $this->uniqueSlug((string) $p->slug . '-copy', 0);
        $row['is_active'] = 0;
        $row['stock'] = null;
        $row['created_at'] = Carbon::now()->toDateTimeString();
        foreach (['sold_count', 'archived_at', 'low_stock'] as $k) if (array_key_exists($k, $row)) $row[$k] = null;
        $new = 0;
        DB::connection()->transaction(function () use ($row, $id, &$new): void {
            $new = (int) DB::table('gates_products')->insertGetId($row);
            if (DB::schema()->hasTable('gates_product_variants')) {
                foreach (DB::table('gates_product_variants')->where('product_id', $id)->where('is_active', 1)->get() as $v) {
                    $vr = (array) $v;
                    unset($vr['id']);
                    $vr['product_id'] = $new;
                    $vr['stock'] = null;
                    if (array_key_exists('low_stock', $vr)) $vr['low_stock'] = null;
                    DB::table('gates_product_variants')->insert($vr);
                }
            }
            if (DB::schema()->hasTable('gates_product_images')) {
                foreach (DB::table('gates_product_images')->where('product_id', $id)->get() as $im) {
                    $ir = (array) $im;
                    unset($ir['id']);
                    $ir['product_id'] = $new;
                    DB::table('gates_product_images')->insert($ir);
                }
            }
        });
        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), 'product.duplicate', 'product', $new, ['from' => $id]);
        $_SESSION['flash_ok'] = 'Copied. The copy is hidden and not counted — set its stock and switch it on when ready.';
        return $res->withHeader('Location', '/admin/products/' . $new)->withStatus(302);
    }

    /** What a variant answers. Free text on the row; these are the ones offered in the editor. */
    public const AXES = ['Size', 'Colour', 'Format', 'Length', 'Option'];

    public function form(Request $req, Response $res, array $args = []): Response
    {
        $id  = (int)($args['id'] ?? 0);
        $row = $id ? (array)DB::table('gates_products')->where('id', $id)->first() : [];

        // Seeds for the Alpine repeaters — stable ids so editing a row does not lose focus,
        // and the DATABASE id carried separately so a save upserts rather than reissuing.
        $variantSeed = [];
        $i = 0;
        // How many people are waiting on each option, shown beside its stock box — which is
        // where somebody is standing when they decide what number to type.
        $waiting = $id ? \AfricaGates\Services\StockAlert::waitingByVariant($id) : [];

        foreach ($id ? \AfricaGates\Services\ShopCatalogue::variants($id) : [] as $v) {
            $variantSeed[] = [
                'id' => ++$i, 'vid' => (int) $v['id'], 'label' => (string) $v['label'],
                'sku' => (string) $v['sku'], 'delta' => (int) $v['delta'],
                'stock' => $v['stock'] === null ? '' : (string) (int) $v['stock'],
                'waiting' => (int) ($waiting[(int) $v['id']] ?? 0),
                // The second answer, the swatch and the per-variant photograph. Seeded as
                // strings because they are bound straight to inputs, and a null in an
                // x-model turns the box into the literal text "null".
                'label2' => (string) ($v['label2'] ?? ''),
                'swatch' => (string) ($v['swatch'] ?? ''),
                'image'  => (string) ($v['image'] ?? ''),
                'live' => true,
            ];
        }

        $imageSeed = [];
        $j = 0;
        if ($id) {
            try {
                foreach (DB::table('gates_product_images')->where('product_id', $id)
                            ->orderBy('sort_order')->orderBy('id')->get() as $im) {
                    $imageSeed[] = ['id' => ++$j, 'iid' => (int) $im->id,
                                    'path' => (string) $im->path, 'alt' => (string) ($im->alt ?? '')];
                }
            } catch (\Throwable) {}
        }

        return $this->view->render($res, 'admin/products/form.twig', [
            'page_title' => $id ? 'Edit product — Admin' : 'New product — Admin',
            'admin_page' => 'products',
            'row'        => $row,
            'is_new'     => !$id,
            'categories' => self::CATEGORIES,
            'tags'       => self::TAGS,
            'axes'       => self::AXES,
            'regions'    => self::REGIONS,
            'sel_regions'=> !empty($row['delivery_regions']) ? (json_decode((string)$row['delivery_regions'], true) ?: []) : [],
            'variant_seed' => $variantSeed,
            'image_seed'   => $imageSeed,
            // For a product with no options at all, the count lives on the product itself.
            'waiting_here' => $id ? \AfricaGates\Services\StockAlert::waiting($id, 0) : 0,
            // Hidden rather than shown-and-dropped when the migration has not run: an editor
            // that silently discards an organiser's work is worse than one missing a section.
            'shop_missing' => \AfricaGates\Support\OptionalColumn::missing('gates_products', [
                'subtitle', 'details', 'variant_axis', 'ships_free', 'is_featured',
            ]),
            'variants_ready' => DB::schema()->hasTable('gates_product_variants'),
            // Who made it (Social\ShopMakers): shown as the @handle it resolves to today, so a
            // handle that moved since the save is shown as the one the profile now answers to.
            'makers_ready' => \AfricaGates\Services\Social\ShopMakers::ready(),
            'maker_value'  => $id ? \AfricaGates\Services\Social\ShopMakers::editorValue($row) : '',
            // Its own flag, because the gallery lives in its own table. The editor used to gate
            // the whole photographs section on `variants_ready`, so a deployment that had run the
            // images migration but not the variants one showed no gallery at all — for no reason
            // either the operator or the code could point at.
            'images_ready' => DB::schema()->hasTable('gates_product_images'),
            // Swatches and the second axis are behind their own migration, so the editor
            // hides those inputs on their own rather than hiding the whole options section —
            // a deployment mid-upgrade can still edit sizes.
            'swatches_ready' => DB::schema()->hasTable('gates_product_variants')
                && OptionalColumn::missing('gates_product_variants',
                       ['swatch', 'swatch_image', 'axis2', 'label2']) === [],
        ]);
    }

    public function save(Request $req, Response $res, array $args = []): Response
    {
        $id      = (int)($args['id'] ?? 0);
        $b       = (array)$req->getParsedBody();
        $adminId = (int)($_SESSION['admin_id'] ?? 0);
        $name    = trim((string)($b['name'] ?? ''));

        if ($name === '') {
            $_SESSION['flash_error'] = 'Product name is required.';
            return $res->withHeader('Location', '/admin/products' . ($id ? '/' . $id : '/new'))->withStatus(302);
        }

        // What was sold out BEFORE anything is written. Read HERE, at the very top: "stock
        // rose" is a comparison, and both halves of it are gone the moment the update below
        // lands. See StockAlert for why a save is the only honest place to notice.
        $wasEmpty = $this->soldOutBefore($id);

        $stockRaw = trim((string)($b['stock'] ?? ''));
        $data = [
            'name'        => $name,
            'slug'        => $this->uniqueSlug(trim((string)($b['slug'] ?? '')) ?: $name, $id),
            'category'    => trim((string)($b['category'] ?? '')) ?: 'Apparel',
            'description' => trim((string)($b['description'] ?? '')),
            'price_naira' => max(0, (int)($b['price_naira'] ?? 0)),
            'tag'         => in_array($b['tag'] ?? '', self::TAGS, true) ? $b['tag'] : null,
            'is_active'   => isset($b['is_active']) ? 1 : 0,
            'sort_order'  => (int)($b['sort_order'] ?? 0),
            // Restrict where this product can be delivered. NULL = nationwide.
            'delivery_regions' => $this->normRegions((array)($b['delivery_regions'] ?? [])),
            // One line under the name, so a buyer does not have to read a paragraph to find
            // out what the thing is.
            'subtitle'     => mb_substr(trim((string) ($b['subtitle'] ?? '')), 0, 200) ?: null,
            // Materials, sizing, washing — the three questions a support inbox answers about
            // apparel forever.
            'details'      => trim((string) ($b['details'] ?? '')) ?: null,
            'variant_axis' => mb_substr(trim((string) ($b['variant_axis'] ?? '')), 0, 40) ?: null,
            // The second question, e.g. Colour beside Size. NULL when the product asks one.
            'variant_axis2'=> mb_substr(trim((string) ($b['variant_axis2'] ?? '')), 0, 40) ?: null,
            'ships_free'   => !empty($b['ships_free']) ? 1 : 0,
            'is_featured'  => !empty($b['is_featured']) ? 1 : 0,
        ];
        // Dropped rather than written when the migration has not run: an operator uploads the
        // zip and runs /__setup/migrate as two separate acts, and a save that 500ed in between
        // would read as the editor breaking rather than a step being outstanding.
        $data = \AfricaGates\Support\OptionalColumn::filter('gates_products', $data, [
            'subtitle', 'details', 'variant_axis', 'variant_axis2', 'ships_free', 'is_featured',
        ]);

        // Who made it — resolved from the @handle once, stored as the holder it names
        // (Social\ShopMakers). A handle that names nobody public is refused out loud and the
        // previous maker kept, rather than silently cleared: a typo must not detach a product
        // from somebody's profile.
        if (\AfricaGates\Services\Social\ShopMakers::ready() && array_key_exists('maker', $b)) {
            $makerRaw = trim((string) $b['maker']);
            if ($makerRaw === '') {
                $data['maker_type'] = null;
                $data['maker_id'] = null;
            } elseif (($m = \AfricaGates\Services\Social\ShopMakers::fromInput($makerRaw)) !== null) {
                $data['maker_type'] = $m['type'];
                $data['maker_id'] = $m['id'];
            } else {
                $_SESSION['flash_error'] = 'No public profile answers to ' . mb_substr($makerRaw, 0, 60) . ' — "Made by" was left as it was; everything else was saved.';
            }
        }

        // Optional cover image — validated + re-encoded; keeps the old one if none sent.
        $cover = $req->getUploadedFiles()['cover'] ?? null;
        if ($cover instanceof UploadedFileInterface && $cover->getError() === UPLOAD_ERR_OK && $cover->getSize() > 0) {
            try {
                $up = $this->uploads->uploadImage($cover, 'products', 1400, 82, $adminId, 'product', $id ?: null, 300);
                $data['cover_path'] = $up['path'];
            } catch (\Throwable $e) {
                $_SESSION['flash_error'] = 'Image rejected: ' . $e->getMessage() . ' — other fields were saved.';
            }
        }

        if ($id) {
            DB::table('gates_products')->where('id', $id)->update($data);
            $this->audit->record($adminId, 'product.update', 'product', $id);
        } else {
            $data['created_at'] = Carbon::now()->toDateTimeString();
            $id = (int)DB::table('gates_products')->insertGetId($data + ['stock' => null]);
            $this->audit->record($adminId, 'product.create', 'product', $id);
        }
        // ── THE COUNT GOES THROUGH THE LEDGER ───────────────────────────────
        //
        // It used to be one more column in the update above, so a typed-over number was a
        // silent rewrite with a generic `product.update` audit row. ShopStock::set() writes the
        // number AND the difference as a `correction` entry with this admin's name on it.
        \AfricaGates\Services\ShopStock::set($id, 0, $stockRaw === '' ? null : max(0, (int) $stockRaw),
            'correction', 'Product form', $adminId);

        $this->saveVariants($id, $b, $adminId);
        // Existing rows first, so the renumbering is settled before new uploads are appended.
        $this->saveImages($id, $b);
        $this->saveGalleryFiles($req, $id, $adminId);

        if (empty($_SESSION['flash_error'])) $_SESSION['flash_ok'] = 'Product saved.';

        // AFTER the flash above, which it appends to rather than replaces — both things
        // happened, and the emails are the half the operator did not press a button for.
        $this->tellTheWaiting($id, $wasEmpty, $req);
        return $res->withHeader('Location', '/admin/products')->withStatus(302);
    }

    /**
     * Which things this product could not sell a moment ago.
     *
     * Keyed by variant id, with 0 meaning the product itself. Read before anything is written,
     * because "it is back" is a comparison between two states and the earlier one is destroyed
     * by the save. An empty array for a new product: nothing can have been waiting for
     * something that did not exist.
     *
     * @return array<int,true>
     */
    private function soldOutBefore(int $id): array
    {
        if ($id <= 0) return [];

        $out = [];
        try {
            $product = DB::table('gates_products')->where('id', $id)->first();
            if (!$product) return [];

            $variants = DB::table('gates_product_variants')->where('product_id', $id)->get();
            if (count($variants) > 0) {
                foreach ($variants as $v) {
                    // NULL is untracked, which is never sold out. Only a real 0 counts.
                    if ($v->stock !== null && (int) $v->stock < 1) $out[(int) $v->id] = true;
                }
                return $out;
            }

            if ($product->stock !== null && (int) $product->stock < 1) $out[0] = true;
        } catch (\Throwable) {}

        return $out;
    }

    /**
     * Anything that was sold out and is not any more: tell the people who asked.
     *
     * Only for things that WERE empty. A product going from 4 to 40 is a restock nobody was
     * waiting on, and emailing about it would spend the single message each person agreed to
     * receive on news they did not ask for.
     *
     * @param array<int,true> $wasEmpty
     */
    private function tellTheWaiting(int $id, array $wasEmpty, Request $req): void
    {
        if ($id <= 0 || $wasEmpty === []) return;

        $base = \AfricaGates\Support\SiteUrl::base($req);
        $told = 0; $left = 0;

        foreach (array_keys($wasEmpty) as $variantId) {
            // release() re-checks that the thing is genuinely available before writing to
            // anybody, so a variant that was deleted or is still empty simply sends nothing.
            $r = \AfricaGates\Services\StockAlert::release($id, (int) $variantId, $this->mailer, $base);
            $told += (int) $r['sent'];
            $left += (int) $r['left'];
        }

        if ($told === 0) return;

        // Appended rather than replacing "Product saved", because both things happened and the
        // second is the one an operator did not press a button for.
        $note = $told . ' ' . ($told === 1 ? 'person was' : 'people were')
            . ' emailed that this is back in stock.'
            . ($left > 0 ? ' ' . $left . ' still waiting — save again to send the next batch.' : '');
        $_SESSION['flash_ok'] = trim((string) ($_SESSION['flash_ok'] ?? '')) !== ''
            ? $_SESSION['flash_ok'] . ' ' . $note
            : $note;
    }

    /**
     * Write the variant rows the form submitted.
     *
     * ── A VARIANT WITH SALES AGAINST IT IS DEACTIVATED, NOT DELETED ──────────
     *
     * An order line points at its variant id. Hard-deleting the row would leave a paid
     * customer attached to nothing — the packing list would show a shirt with no size, and
     * every "how many did we sell in large" answer would change retroactively.
     *
     * A variant nobody has bought IS deleted, because that is a typo being corrected rather
     * than history being rewritten, and a graveyard of inactive mistakes makes the editor
     * unreadable.
     *
     * @param array<string,mixed> $b
     */
    private function saveVariants(int $productId, array $b, int $adminId = 0): void
    {
        // Absent, not empty. A form posted from a deployment whose migration has not run has
        // no variant inputs at all, and treating that as "delete every variant" would wipe the
        // sizes the moment somebody edited a description.
        if (!array_key_exists('var_label', $b)) return;
        if (!DB::schema()->hasTable('gates_product_variants')) return;

        $labels = (array) $b['var_label'];
        $ids    = (array) ($b['var_id'] ?? []);
        $skus   = (array) ($b['var_sku'] ?? []);
        $deltas = (array) ($b['var_delta'] ?? []);
        $stocks = (array) ($b['var_stock'] ?? []);
        $axis   = mb_substr(trim((string) ($b['variant_axis'] ?? '')), 0, 40) ?: null;
        // The second question, and the per-row swatch and photograph. All optional: a product
        // with one axis and no colours posts these empty and behaves exactly as before.
        $labels2 = (array) ($b['var_label2'] ?? []);
        $swatches = (array) ($b['var_swatch'] ?? []);
        $shots    = (array) ($b['var_image'] ?? []);
        $axis2  = mb_substr(trim((string) ($b['variant_axis2'] ?? '')), 0, 40) ?: null;

        $now = Carbon::now()->toDateTimeString();
        $kept = [];
        $order = 0;

        foreach ($labels as $i => $rawLabel) {
            $label = trim((string) $rawLabel);
            if ($label === '') continue;                 // an empty spare row from the editor

            $rawStock = trim((string) ($stocks[$i] ?? ''));
            $row = [
                'product_id' => $productId,
                'label'      => mb_substr($label, 0, 80),
                'axis'       => $axis,
                'sku'        => mb_substr(trim((string) ($skus[$i] ?? '')), 0, 60) ?: null,
                'price_delta_naira' => (int) ($deltas[$i] ?? 0),
                'is_active'  => 1,
                'sort_order' => $order++,
                'updated_at' => $now,
            ];

            // The second axis, the swatch and the per-variant photograph, dropped whole if
            // this deployment has not migrated — so an editor that is ahead of the database
            // saves the sizes it can rather than throwing on the columns it cannot.
            $row += OptionalColumn::filter('gates_product_variants', [
                'label2' => mb_substr(trim((string) ($labels2[$i] ?? '')), 0, 80) ?: null,
                // NULL when there is no second answer, not the axis name: `axis2` set with
                // `label2` empty would make ShopCatalogue::axes() offer a question with no
                // choices in it.
                'axis2'  => trim((string) ($labels2[$i] ?? '')) !== '' ? $axis2 : null,
                // Validated on the way in as well as on the way out — it reaches a `style`
                // attribute, and a row can also arrive from a restored backup. Anything that
                // is not a hex colour is stored as NULL, and the page shows the label alone.
                'swatch' => Swatch::store((string) ($swatches[$i] ?? '')),
                'swatch_image' => self::variantImage((string) ($shots[$i] ?? '')),
            ], ['label2', 'axis2', 'swatch', 'swatch_image']);

            $vid = (int) ($ids[$i] ?? 0);
            try {
                if ($vid > 0 && DB::table('gates_product_variants')->where('id', $vid)
                        ->where('product_id', $productId)->exists()) {
                    DB::table('gates_product_variants')->where('id', $vid)->update($row);
                } else {
                    $vid = (int) DB::table('gates_product_variants')
                        ->insertGetId($row + ['created_at' => $now, 'stock' => null]);
                }
                $kept[] = $vid;
                // '' is UNTRACKED and 0 is SOLD OUT. Two different statements, and an intval()
                // would flatten every uncounted size into one nobody can buy. Written through
                // the ledger, as the product's own count is (see save()).
                \AfricaGates\Services\ShopStock::set($productId, $vid, $rawStock === '' ? null : max(0, (int) $rawStock),
                    'correction', 'Product form', $adminId);
            } catch (\Throwable $e) {
                error_log('[shop] could not save variant "' . $label . '": ' . $e->getMessage());
            }
        }

        try {
            $gone = DB::table('gates_product_variants')->where('product_id', $productId)
                ->whereNotIn('id', $kept ?: [0])->get();
            foreach ($gone as $v) {
                $sold = DB::table('gates_orders')
                    ->where('items_json', 'like', '%"variant_id":' . (int) $v->id . '%')
                    ->whereIn('status', ['paid', 'pending'])->count();
                if ($sold > 0) {
                    DB::table('gates_product_variants')->where('id', (int) $v->id)
                        ->update(['is_active' => 0, 'updated_at' => $now]);
                } else {
                    DB::table('gates_product_variants')->where('id', (int) $v->id)->delete();
                }
            }
        } catch (\Throwable $e) {
            error_log('[shop] could not tidy removed variants: ' . $e->getMessage());
        }
    }

    /**
     * The gallery: existing rows re-ordered or removed, plus any newly uploaded files.
     *
     * Paths only — the FILES go through {@see UploadService} exactly as the cover does, so a
     * gallery image gets the same validation, re-encoding and minimum-size check. An editor
     * that accepted an arbitrary path here would be an open redirect for image tags.
     *
     * @param array<string,mixed> $b
     */
    /**
     * A per-variant photograph path, or NULL.
     *
     * Only a same-site path or an absolute http(s) URL. `//host/x` is protocol-relative — i.e.
     * somebody else's server — and is refused rather than stripped to a local path, because a
     * stripped one 404s and reads as "the field did not save" instead of "that was refused".
     * `data:` and `javascript:` are refused for the obvious reason.
     *
     * Validated on the way IN so a value that would be dropped at render time is never
     * stored: a field that appears to save and then shows nothing looks like a broken editor.
     */
    private static function variantImage(string $raw): ?string
    {
        $v = trim($raw);
        if ($v === '') return null;
        if (preg_match('#^https?://#i', $v) === 1) return mb_substr($v, 0, 500);
        if (str_starts_with($v, '//')) return null;
        if (str_starts_with($v, '/')) return mb_substr($v, 0, 500);
        if (preg_match('#^[A-Za-z0-9._/\-]+$#', $v) === 1 && !str_contains($v, '..')) {
            return mb_substr('/' . ltrim($v, '/'), 0, 500);
        }
        return null;
    }

    private function saveImages(int $productId, array $b): void
    {
        if (!DB::schema()->hasTable('gates_product_images')) return;

        $now = Carbon::now()->toDateTimeString();
        $kept = [];
        $order = 0;

        // Rows the editor still lists. `img_path` is echoed back from what we stored, and
        // anything that is not a path we already have is ignored rather than trusted.
        $ids   = (array) ($b['img_id'] ?? []);
        $alts  = (array) ($b['img_alt'] ?? []);
        foreach ($ids as $i => $rawId) {
            $iid = (int) $rawId;
            if ($iid <= 0) continue;
            try {
                $ok = DB::table('gates_product_images')->where('id', $iid)
                    ->where('product_id', $productId)
                    ->update(['alt' => mb_substr(trim((string) ($alts[$i] ?? '')), 0, 300) ?: null,
                              'sort_order' => $order++]);
                if ($ok !== false) $kept[] = $iid;
            } catch (\Throwable) {}
        }

        // Anything the editor dropped. Deleted outright: an image is not a record of a sale,
        // and keeping a hidden one would mean the editor shows a row somebody removed.
        if (array_key_exists('img_id', $b)) {
            try {
                DB::table('gates_product_images')->where('product_id', $productId)
                    ->whereNotIn('id', $kept ?: [0])->delete();
            } catch (\Throwable) {}
        }
    }

    /**
     * Newly uploaded gallery files. Separate from {@see saveImages()} because the request is
     * needed and the ordering must come after the existing rows have been renumbered.
     */
    private function saveGalleryFiles(Request $req, int $productId, int $adminId): void
    {
        if (!DB::schema()->hasTable('gates_product_images')) return;

        $files = $req->getUploadedFiles()['gallery'] ?? [];
        if (!is_array($files)) $files = [$files];
        if ($files === []) return;

        $now = Carbon::now()->toDateTimeString();
        try {
            $next = (int) DB::table('gates_product_images')->where('product_id', $productId)
                ->max('sort_order');
        } catch (\Throwable) { $next = 0; }

        foreach ($files as $f) {
            if (!$f instanceof UploadedFileInterface) continue;
            if ($f->getError() !== UPLOAD_ERR_OK || $f->getSize() < 1) continue;
            try {
                // The SAME validation the cover gets. A gallery image nobody checked is a
                // gallery image somebody uploaded a 12MB TIFF into.
                $up = $this->uploads->uploadImage($f, 'products', 1400, 82, $adminId,
                                                  'product', $productId ?: null, 300);
                DB::table('gates_product_images')->insert([
                    'product_id' => $productId, 'path' => $up['path'],
                    'sort_order' => ++$next, 'created_at' => $now,
                ]);
            } catch (\Throwable $e) {
                $_SESSION['flash_error'] = 'One gallery image was rejected: ' . $e->getMessage();
            }
        }
    }

    public function delete(Request $req, Response $res, array $args): Response
    {
        $id  = (int)($args['id'] ?? 0);
        $row = $id ? DB::table('gates_products')->where('id', $id)->first() : null;
        // ── A PRODUCT THAT HAS BEEN ORDERED IS ARCHIVED, NEVER DELETED ──────
        //
        // Orders, refunds, the stock ledger and the reports all point at it; deleting it was a
        // receipt naming a product that exists nowhere. Refused here with the way out named.
        if ($row && self::ordered((string) $row->slug)) {
            $_SESSION['flash_error'] = (string) $row->name . ' has been ordered, so it cannot be deleted — archive it instead.';
            return $res->withHeader('Location', '/admin/products')->withStatus(302);
        }
        if ($row) {
            DB::table('gates_products')->where('id', $id)->delete();
            $this->audit->record((int)($_SESSION['admin_id'] ?? 0), 'product.delete', 'product', $id);
            $_SESSION['flash_ok'] = 'Product deleted.';
        }
        return $res->withHeader('Location', '/admin/products')->withStatus(302);
    }

    /** Slugify + guarantee uniqueness (excluding the row being edited). */
    private function uniqueSlug(string $base, int $excludeId): string
    {
        // Slug::make, which FOLDS accents rather than deleting them. A product called
        // "Àdìrẹ Tote" slugged to "d-r-tote" here, same defect as the nominee URLs.
        $base = \AfricaGates\Support\Slug::make($base) ?: 'product';
        $slug = $base; $i = 1;
        while (DB::table('gates_products')->where('slug', $slug)->where('id', '!=', $excludeId)->exists()) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }

    /**
     * Whitelist + JSON-encode the selected delivery regions. Returns NULL (=
     * nationwide) when nothing is selected OR every region is selected — so the
     * stored value only ever represents a genuine restriction.
     */
    private function normRegions(array $selected): ?string
    {
        $regions = array_values(array_intersect(self::REGIONS, $selected));
        if (count($regions) === 0 || count($regions) === count(self::REGIONS)) {
            return null;
        }
        return json_encode($regions);
    }
}
