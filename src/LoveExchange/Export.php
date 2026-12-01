<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The whole of Love Exchange as one bundle, and back (plan §1B). Every `lx_` table and every
 * `lx_` setting, each table with the SHA-256 of its rows so an import can prove it received
 * what was sent. A move that has been rehearsed weekly by LexExportRoundTripTest is a non-event;
 * one attempted for the first time on the day is a project.
 *
 * Import goes into EMPTY tables only. Merging two Love Exchanges is a different operation with
 * its own questions (whose LEX-ND-2026-00001 wins?) and is refused rather than guessed at.
 * Uploaded files (evidence, invoices) join the bundle when the storage port lands.
 */
final class Export
{
    public const FORMAT = 1;

    /** @return array{format:int, made_at:string, tables:array<string,array{sha256:string,rows:list<array<string,mixed>>}>, settings:array<string,string>} */
    public static function bundle(): array
    {
        $tables = [];
        foreach (Tables::ALL as $t) {
            if (!SchemaHas::table($t)) continue;
            $q = DB::table($t);
            foreach (self::order($t) as $col) $q->orderBy($col);
            $rows = array_map(static fn ($r) => (array) $r, $q->get()->all());
            $tables[$t] = ['sha256' => self::digest($rows), 'rows' => $rows];
        }
        return ['format' => self::FORMAT, 'made_at' => Carbon::now()->toIso8601String(), 'tables' => $tables,
                'settings' => Module::settings()->all()];
    }

    /**
     * @param array<string,mixed> $bundle
     * @return array{0:bool,1:string}
     */
    public static function import(array $bundle): array
    {
        if ((int) ($bundle['format'] ?? 0) !== self::FORMAT) return [false, 'This bundle was made by a different version of the export.'];
        $tables = (array) ($bundle['tables'] ?? []);
        foreach ($tables as $t => $body) {
            if (!in_array($t, Tables::ALL, true)) return [false, "The bundle holds a table Love Exchange does not own: $t."];
            if (self::digest((array) ($body['rows'] ?? [])) !== (string) ($body['sha256'] ?? '')) {
                return [false, "The rows of $t do not match their checksum; the bundle is damaged."];
            }
            if (!SchemaHas::table($t)) return [false, "This database has no $t table; run the migrations first."];
            if (DB::table($t)->exists()) return [false, "$t already holds rows. An import goes into an empty Love Exchange only."];
        }
        DB::transaction(static function () use ($tables, $bundle): void {
            foreach (Tables::ALL as $t) {
                foreach (array_chunk((array) ($tables[$t]['rows'] ?? []), 200) as $chunk) DB::table($t)->insert($chunk);
            }
            foreach ((array) ($bundle['settings'] ?? []) as $k => $v) Module::settings()->set((string) $k, (string) $v);
        });
        return [true, 'Imported ' . count($tables) . ' tables.'];
    }

    /** @param list<array<string,mixed>> $rows */
    public static function digest(array $rows): string
    {
        // Values as strings: the same row reads `5` from one driver and "5" from another, and a
        // checksum must describe the data, not the driver that last carried it.
        $norm = array_map(static fn (array $r) => array_map(static fn ($v) => $v === null ? null : (string) $v, $r), $rows);
        return hash('sha256', (string) json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * A stable order, or the checksum describes the driver's mood. lx_sequences has no `id`:
     * its key is (scope, year), and ordering by scope alone leaves one scope's years in
     * whatever order the engine returns them — two exports of the same data, two digests.
     *
     * @return list<string>
     */
    private static function order(string $table): array
    {
        return $table === Tables::SEQUENCES ? ['scope', 'year'] : ['id'];
    }
}
