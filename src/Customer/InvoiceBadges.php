<?php

declare(strict_types=1);

namespace Kandoo\Cloud\Customer;

/**
 * PRODUCT-LOGIC §5: after login the customer sees every invoice of the number, grouped by store,
 * with badges — paid / balance due / new.
 *
 * Two rules keep this honest:
 *  - a money badge is derived only from the balance the Hub **recorded** (`remaining_balance`).
 *    The Cloud never computes amounts, so an invoice without a recorded balance gets no money
 *    badge at all rather than a guess;
 *  - `new` means the customer has never opened that invoice, which is exactly what a
 *    `cloud_customer_invoice_views` row says (written on the detail page, not on the list).
 *
 * Pure functions over a row: no database, no clock, no configuration.
 */
final class InvoiceBadges
{
    public const PAID = 'paid';
    public const BALANCE_DUE = 'balance_due';
    public const NEW = 'new';
    public const REVOKED = 'revoked';
    public const SUPERSEDED = 'superseded';

    /**
     * @param array<string, mixed> $row a public_invoices row joined with the customer's first view
     * @return list<string> money badge first, then `new`
     */
    public static function forRow(array $row): array
    {
        // §3: a cancelled or replaced sale is a state, not money owed. The contract keeps its public
        // snapshot and an explicit lifecycle status, so the list says exactly that and nothing else —
        // a recorded balance on a revoked invoice is history, not a debt to show.
        $status = self::STATES[(string) ($row['lifecycle_status'] ?? 'ISSUED')] ?? null;
        if ($status !== null) { return [$status]; }
        $badges = [];
        $balance = $row['remaining_balance'] ?? null;
        if ($balance !== null) {
            // A recorded zero (or a credit) is settled; a positive remainder is money still owed.
            $badges[] = (int) $balance > 0 ? self::BALANCE_DUE : self::PAID;
        }
        if (($row['first_viewed_at'] ?? null) === null) { $badges[] = self::NEW; }
        return $badges;
    }

    /** Lifecycle values that are shown as a state rather than as money. */
    private const STATES = ['REVOKED' => self::REVOKED, 'SUPERSEDED' => self::SUPERSEDED];

    /**
     * Stores that have at least one unopened invoice, in list order — the §5
     * "new invoice from <store>" banner. One line per store, however many invoices are new,
     * and a cancelled or replaced invoice is never "new": it is not something to act on.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string> store names
     */
    public static function newStores(array $rows): array
    {
        $names = [];
        foreach ($rows as $row) {
            $name = (string) ($row['store_name'] ?? '');
            if ($name === '' || ($row['first_viewed_at'] ?? null) !== null) { continue; }
            if (isset(self::STATES[(string) ($row['lifecycle_status'] ?? 'ISSUED')])) { continue; }
            if (!in_array($name, $names, true)) { $names[] = $name; }
        }
        return $names;
    }
}
