<?php
// app/Models/Quotation.php

namespace App\Models;

use App\Support\RichText;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Quotation extends Model
{
    use HasFactory;

    protected $table = 'quotations';
    protected $primaryKey = 'quote_id';
    public $timestamps = true;

    protected $fillable = [
        'quote_number',
        'client_id',
        'client_name',
        'client_ice',
        'quote_date',
        'valid_until',
        'total_amount',
        'discount',
        'final_amount',
        'status',
        'notes',
        'terms_conditions',
        'observation',
        'created_by',
    ];

    protected $casts = [
        'quote_date' => 'date',
        'valid_until' => 'date',
        'total_amount' => 'decimal:2',
        'discount' => 'decimal:2',
        'final_amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function setObservationAttribute($value)
    {
        $this->attributes['observation'] = RichText::sanitize($value);
    }

    public function getObservationHtmlAttribute()
    {
        return RichText::render($this->observation);
    }

    public function client()
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items()
    {
        return $this->hasMany(QuotationItem::class, 'quote_id');
    }

    /**
     * Generate quote number with format 001/YYYY (starts from 001 each year).
     * The next number follows the highest one among the existing quotations, so
     * deleted quotations and manually typed numbers in another format are ignored.
     */
    public static function generateQuoteNumber()
    {
        $year = date('Y');

        $highest = self::where('quote_number', 'like', '%/' . $year)
            ->pluck('quote_number')
            ->map(fn ($number) => preg_match('/^(\d+)\/' . $year . '$/', $number, $match) ? (int) $match[1] : 0)
            ->max() ?? 0;

        return str_pad($highest + 1, 3, '0', STR_PAD_LEFT) . '/' . $year;
    }
}
