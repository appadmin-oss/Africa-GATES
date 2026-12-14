<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * WHO MADE A SHOP PRODUCT, AND WHAT A PROFILE SELLS IN THE SHOP.
 *
 * The owner (14 Dec 2026), of a profile's Business tab: "this gets linked to the shop". A
 * nominee's business showcase (Business\Showcase) is what they SAY they offer; a product in
 * `/shop` is something a supporter can actually buy today, through checkout, delivery and
 * refunds the platform already runs. So the link goes both ways, from one pair of columns:
 *
 *   - the Business tab on `/@handle` lists the holder's active products, each linking to
 *     `/shop/{slug}`, with a way into the whole shop;
 *   - `/shop/{slug}` says "Made by @handle" and links back to the profile.
 *
 * A product points at a HOLDER (`maker_type` + `maker_id`, the same pair a handle points at),
 * never at handle text: handles move when staff link a nominee to their profile, holders do
 * not. Staff type the @handle in the product editor and {@see fromInput()} resolves it once.
 *
 * A nominee row that has since been linked to a profile still counts as that profile's — the
 * profile page asks for its own id AND every nominee row standing as it — so linking two
 * records never makes a product vanish from the profile it was attached to.
 *
 * The maker shown on a product is checked LIVE on every read through {@see Handles::resolve()}:
 * a withdrawn nominee or an unapproved profile is not advertised from the shop, and the
 * product simply sells as an Africa GATES product again. Nothing here is ordered or boosted by
 * money (D15): a profile lists its own products, newest first, and that is all.
 */
final class ShopMakers
{
    public const TYPES = ['profile', 'nominee'];

    /** How many products the tab shows before "see all in the shop". */
    public const SHOWN = 8;

    public static function ready(): bool
    {
        return SchemaHas::column('gates_products', 'maker_type') && SchemaHas::column('gates_products', 'maker_id');
    }

    /**
     * What staff typed into "Made by" — `@ngozi`, `ngozi`, or a pasted `…/@ngozi` address.
     *
     * @return array{type:string,id:int,handle:string}|null  null when it names nobody public
     */
    public static function fromInput(string $raw): ?array
    {
        $s = trim($raw);
        if ($s === '') return null;
        if (preg_match('~/@([A-Za-z0-9_]{2,30})(?:[/?#]|$)~', $s, $m)) $s = $m[1];
        $s = ltrim($s, '@');
        if (!preg_match('/^[A-Za-z0-9_]{2,30}$/', $s)) return null;
        $r = Handles::resolve($s);
        return $r !== null && in_array($r['type'], self::TYPES, true) ? $r : null;
    }

    /**
     * The maker a product names, if they are still public.
     *
     * @param array<string,mixed>|object $product
     * @return array{handle:string,name:string}|null
     */
    public static function of(array|object $product): ?array
    {
        $p = (array) $product;
        $type = (string) ($p['maker_type'] ?? '');
        $id = (int) ($p['maker_id'] ?? 0);
        if ($id <= 0 || !in_array($type, self::TYPES, true) || !Handles::ready()) return null;
        try {
            $h = $type === 'profile' ? Handles::forProfile($id) : Handles::forNominee($id);
            $r = $h !== null ? Handles::resolve($h) : null;
            if ($r === null) return null;
            $name = $r['type'] === 'profile'
                ? DB::table('gates_profiles')->where('id', $r['id'])->value('display_name')
                : DB::table('gates_nominees')->where('id', $r['id'])->value('name');
            return ['handle' => $r['handle'], 'name' => trim((string) $name)];
        } catch (\Throwable $e) {
            error_log('[shop-makers] ' . $e->getMessage());
            return null;
        }
    }

    /** The handle to put back in the editor's "Made by" box, or '' for nobody. */
    public static function editorValue(array $product): string
    {
        $m = self::of($product);
        return $m !== null ? '@' . $m['handle'] : '';
    }

    /**
     * A holder's products in the shop, newest first.
     *
     * @param list<int> $nomineeIds  for a profile: every nominee row standing as it
     * @return list<array{name:string,slug:string,url:string,subtitle:string,cover:string,price_naira:int,sold_out:bool}>
     */
    public static function forHolder(string $type, int $id, array $nomineeIds = []): array
    {
        if ($id <= 0 || !in_array($type, self::TYPES, true) || !self::ready()) return [];
        $nomineeIds = array_values(array_filter(array_map('intval', $nomineeIds), static fn (int $n) => $n > 0));
        try {
            $q = DB::table('gates_products')->where('is_active', 1)
                ->where(static function ($w) use ($type, $id, $nomineeIds): void {
                    $w->where(static fn ($x) => $x->where('maker_type', $type)->where('maker_id', $id));
                    if ($type === 'profile' && $nomineeIds !== []) {
                        $w->orWhere(static fn ($x) => $x->where('maker_type', 'nominee')->whereIn('maker_id', $nomineeIds));
                    }
                })
                ->orderByDesc('id')->limit(self::SHOWN + 1);
            $hasSub = SchemaHas::column('gates_products', 'subtitle');
            $out = [];
            foreach ($q->get() as $r) {
                $stock = $r->stock;
                $out[] = [
                    'name'        => (string) $r->name,
                    'slug'        => (string) $r->slug,
                    'url'         => '/shop/' . rawurlencode((string) $r->slug),
                    'subtitle'    => $hasSub ? trim((string) ($r->subtitle ?? '')) : '',
                    'cover'       => (string) ($r->cover_path ?? ''),
                    'price_naira' => (int) $r->price_naira,
                    // Only the product's own count: a product sold by its options keeps the
                    // count on the variants, and is shown as available (its page says the rest).
                    'sold_out'    => $stock !== null && (int) $stock <= 0 && !self::hasVariants((int) $r->id),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            error_log('[shop-makers] ' . $e->getMessage());
            return [];
        }
    }

    private static function hasVariants(int $productId): bool
    {
        return SchemaHas::table('gates_product_variants')
            && DB::table('gates_product_variants')->where('product_id', $productId)->exists();
    }
}
