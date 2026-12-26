<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\BelongsToTenant;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use HasFactory, BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'name',
        'sku',
        'barcode',
        'qr_code',
        'code_type',
        'unit',
        'category_id',
        'supplier_id',
        'stock',
        'cost_price',
        'price',
        'reorder_level',
        'image_path',
        'description',
        'track_expiry',
        'manufacture_date',
        'expiry_date',
    ];

    protected $casts = [
        'track_expiry' => 'boolean',
    ];

    protected $appends = ['image_url'];

    // Computed full URL for the product image (HTTPS-safe API media route with DB blob fallback)
    public function getImageUrlAttribute(): ?string
    {
        $path = $this->image_path;
        if (!$path) {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL) || str_starts_with($path, 'data:image/')) {
            return $path;
        }

        if ($this->id) {
            $fingerprint = substr(md5((string) $path . '|' . ($this->updated_at?->getTimestamp() ?? '')), 0, 10);
            $url = url("/api/media/products/{$this->id}?v={$fingerprint}");

            $isHttps = false;
            try {
                $req = request();
                $isHttps = $req->isSecure()
                    || strtolower((string) $req->header('X-Forwarded-Proto')) === 'https'
                    || str_starts_with((string) config('app.url'), 'https://');
            } catch (\Throwable $e) {
                $isHttps = str_starts_with((string) config('app.url'), 'https://');
            }

            if ($isHttps && str_starts_with($url, 'http://')) {
                $url = 'https://' . substr($url, 7);
            }

            return $url;
        }

        return Storage::disk('public')->url($path);
    }

    public function storedImage()
    {
        return $this->hasOne(ProductImage::class);
    }

    // Relationships
    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function saleItems()
    {
        return $this->hasMany(SaleItem::class);
    }

    public function purchaseItems()
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function sales()
    {
        return $this->belongsToMany(Sale::class, 'sale_items')
                    ->withPivot('id', 'tenant_id', 'quantity', 'price', 'cost_price', 'subtotal')
                    ->withTimestamps();
    }

    public function purchases()
    {
        return $this->belongsToMany(Purchase::class, 'purchase_items')
                    ->withPivot('id', 'tenant_id', 'quantity', 'cost_price')
                    ->withTimestamps();
    }
}
