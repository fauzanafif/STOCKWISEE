<?php

namespace App\Models;

use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sales Information (SI): reference data for selling — a price for a customer / item, a product specification,
 * commercial terms, a note. Only a reference: a quotation copies what it uses, so changing SI never changes a
 * quotation or an order.
 */
class SalesInformation extends Model
{
    public const KINDS = ['PRICE' => 'Harga referensi', 'SPEC' => 'Spesifikasi produk', 'TERMS' => 'Syarat komersial', 'NOTE' => 'Catatan pelanggan'];

    protected $table = 'sales_informations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['valid_from' => 'date', 'valid_until' => 'date', 'is_active' => 'boolean', 'price' => 'decimal:2'];
    }

    public static function ready(): bool
    {
        return SchemaCache::hasTable('sales_informations');
    }

    /** Until migration 2026_12_14_100000 an approved quotation writes nothing here. */
    public static function fromQuotationReady(): bool
    {
        return SchemaCache::hasColumn('sales_informations', 'sales_quotation_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(SalesQuotation::class, 'sales_quotation_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
