<?php

namespace App\Support;

use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\DB;

/** The head of a STOCKWISE PO: the supplier (picked first), its address and the ship-to. */
final class PoHeader
{
    /** Until the migration has run a PO keeps no addresses. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('purchase_orders', 'ship_to_name');
    }

    public static function rules(): array
    {
        return [
            // the supplier the PO is for: every item must be its (Purchase Information)
            'vendor_id' => ['nullable', 'integer', 'exists:vendors,id'],
            'site_id' => ['nullable', 'integer', 'exists:sites,id'],
            'date' => ['nullable', 'date'],
            'supplier_address' => ['nullable', 'string', 'max:255'],
            'ship_to_name' => ['nullable', 'string', 'max:150'],
            'ship_to_address' => ['nullable', 'string', 'max:255'],
            // keep the address typed in the Vendor master too
            'save_supplier_address' => ['sometimes', 'boolean'],
        ];
    }

    /** The columns of a new PO of this vendor. */
    public static function columns(array $data, int $vendorId): array
    {
        if (! self::ready()) {
            return [];
        }
        $text = fn (string $k) => ($v = trim((string) ($data[$k] ?? ''))) === '' ? null : $v;

        return ['supplier_address' => $text('supplier_address') ?? Vendor::whereKey($vendorId)->value('address'),
            'ship_to_name' => $text('ship_to_name'), 'ship_to_address' => $text('ship_to_address')];
    }

    public static function saveAddress(User $user, array $data, int $vendorId): void
    {
        $address = trim((string) ($data['supplier_address'] ?? ''));
        if (! empty($data['save_supplier_address']) && $address !== '' && $user->hasPermission('master.vendor.manage')) {
            Vendor::whereKey($vendorId)->update(['address' => $address]);
        }
    }

    /** @return list<array{key:string, name:string, address:?string, site_id:?int}> where goods may be sent: the sites, then their warehouses */
    public static function places(): array
    {
        $sites = DB::table('sites')->where('is_active', true)->orderBy('id')->get(['id', 'code', 'name', 'address']);
        $warehouses = DB::table('warehouses')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'site_id', ...(SchemaCache::hasColumn('warehouses', 'address') ? ['address'] : [])]);

        return [...$sites->map(fn ($s) => ['key' => "site-{$s->id}", 'name' => $s->name, 'address' => $s->address, 'site_id' => (int) $s->id])->all(),
            ...$warehouses->map(fn ($w) => ['key' => "warehouse-{$w->id}", 'name' => $w->name ?: $w->code, 'address' => ($w->address ?? null) ?: $sites->firstWhere('id', $w->site_id)?->address, 'site_id' => $w->site_id ? (int) $w->site_id : null])->all()];
    }
}
