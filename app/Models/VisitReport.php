<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VisitReport extends Model
{
    use HasFactory;

    protected $table = 'visit_reports';

    protected $fillable = ['active', 'checkin_id', 'user_id','customer_id', 'visit_type_id', 'report_title', 'description', 'created_by', 'deleted_at', 'created_at', 'updated_at'];

    public function createdbyname()
    {
        return $this->belongsTo('App\Models\User', 'created_by', 'id')->select('id','name');
    }

    public function users()
    {
        return $this->belongsTo('App\Models\User', 'user_id', 'id')->select('id','name','mobile');
    }

    public function customers()
    {
        return $this->belongsTo('App\Models\Customers', 'customer_id', 'id');
    }

    public function visittypename()
    {
        return $this->belongsTo('App\Models\VisitType', 'visit_type_id', 'id')->select('id','type_name');
    }

    public function customeraddress()
    {
        return $this->belongsTo('App\Models\Address', 'customer_id', 'customer_id')->select('id','address1', 'address2', 'landmark', 'locality', 'customer_id', 'user_id', 'country_id', 'state_id','district_id' ,'city_id', 'pincode_id','zipcode');
    }

    /**
     * One-to-one relation to the AI enrichment row.
     * Returns null if this visit hasn't been enriched yet
     * (e.g. old rows created before the pilot shipped).
     */
    public function enrichment()
    {
        return $this->hasOne(VisitReportEnrichment::class, 'visit_report_id', 'id');
    }

    /* ------------------------------------------------------------------
     * Retailer / distributor resolution
     * ------------------------------------------------------------------
     * The real person being visited is NOT stored in visit_reports.customer_id
     * (that column is null on all 2088 rows). It's linked indirectly:
     *
     *     visit_report.checkin_id  →  check_in.entity_type + entity_id
     *
     * `entity_type` is either 'secondary_customer' (retailer) or 'distributor'.
     * We expose both relations so Eloquent can eager-load them without joining
     * the wrong table for the wrong entity_type.
     * ------------------------------------------------------------------ */

    public function checkin()
    {
        return $this->belongsTo(CheckIn::class, 'checkin_id', 'id');
    }

    /** Retailer (secondary_customer) — populated only when check_in.entity_type = 'secondary_customer' */
    public function retailer()
    {
        return $this->hasOneThrough(
            SecondaryCustomer::class,
            CheckIn::class,
            'id',          // check_in.id
            'id',          // secondary_customers.id
            'checkin_id',  // visit_reports.checkin_id
            'entity_id'    // check_in.entity_id
        )->where('check_in.entity_type', 'secondary_customer');
    }

    /** Distributor (master_distributor) — populated only when check_in.entity_type = 'distributor' */
    public function distributor()
    {
        return $this->hasOneThrough(
            MasterDistributor::class,
            CheckIn::class,
            'id',
            'id',
            'checkin_id',
            'entity_id'
        )->where('check_in.entity_type', 'distributor');
    }

    /**
     * One-shot accessor: "$visit->customer_display_name" returns whatever we can
     * resolve — retailer shop/owner name, distributor trade/legal name, or null.
     *
     * Tries these in order so rep-facing UI shows the most recognizable label:
     *   1. Retailer shop_name (e.g. "Arnachaal Agency")
     *   2. Retailer owner_name (e.g. "Arnachalam")
     *   3. Distributor trade_name
     *   4. Distributor legal_name
     *   5. null (genuinely no entity linked — old rows pre-entity_type)
     */
    public function getCustomerDisplayNameAttribute(): ?string
    {
        if ($this->retailer) {
            return $this->retailer->shop_name
                ?: $this->retailer->owner_name
                ?: null;
        }
        if ($this->distributor) {
            return $this->distributor->trade_name
                ?: $this->distributor->legal_name
                ?: null;
        }
        return null;
    }

    /** Lowercase label ("Retailer" / "Distributor" / "Customer") for the UI. */
    public function getCustomerKindAttribute(): string
    {
        if ($this->retailer)    return 'Retailer';
        if ($this->distributor) return 'Distributor';
        return 'Customer';
    }
}
