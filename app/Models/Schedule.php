<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Schedule extends Model
{
    protected $fillable = [
        'name','service_slug','service_slugs','timezone','slot_minutes','capacity','week','overrides',
    ];
    protected $casts = [
        'week' => 'array',
        'overrides' => 'array',
        'service_slugs' => 'array',
    ];

    public function selectedServiceSlugs(): array
    {
        return $this->service_slugs ?? ($this->service_slug ? [$this->service_slug] : []);
    }

    public function setServiceSlugsAttribute(array $slugs): void
    {
        $slugs = array_values(array_unique($slugs));
        $this->attributes['service_slug'] = $slugs[0] ?? null;
        $this->attributes['service_slugs'] = count($slugs) > 1 ? $this->castAttributeAsJson('service_slugs', $slugs) : null;
    }
}
