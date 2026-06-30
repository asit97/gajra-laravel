<x-app-layout>
{{--
    Visit Report detail page.
    Intentionally uses explicit inline `color:` on every text element because
    the FieldKonnect theme inherits light text colour from somewhere and
    paragraphs render invisible on white card bodies otherwise.
--}}
<style>
    .vr-detail p, .vr-detail td, .vr-detail li, .vr-detail strong, .vr-detail span { color: #212529; }
    .vr-detail .vr-label { color: #6c757d; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.03em; font-weight: 600; }
    .vr-detail .vr-value { color: #212529; font-size: 1rem; font-weight: 500; }
    .vr-detail .vr-section-h { color: #212529; font-size: 1.1rem; font-weight: 600; margin-bottom: 0.5rem; }
</style>

<div class="vr-detail">

{{-- Flash messages from controller actions (e.g. "Generating AI insights…") --}}
@if (session('status'))
    <div class="alert" style="background:#e8f5e9; color:#1b5e20; border:1px solid #a5d6a7; padding: 10px 14px; margin-bottom: 14px; border-radius: 4px;">
        {{ session('status') }}
    </div>
@endif

<div class="row">
  <div class="col-md-12">
    <div class="card">
      <div class="card-header card-header-icon card-header-theme">
        <div class="card-icon">
          <i class="material-icons">perm_identity</i>
        </div>
        <h4 class="card-title">
          Visit Report #{{ $visitreport->id }}
          <span class="float-right">
            <a href="{{ url('visitreports') }}" class="btn btn-sm btn-theme" title="Back to list">
              <i class="material-icons">arrow_back</i>
            </a>
          </span>
        </h4>
      </div>

      <div class="card-body">

        {{-- Meta grid --}}
        <div class="row" style="margin-bottom: 1rem;">
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            <div class="vr-label">Sales rep</div>
            <div class="vr-value">{{ optional($visitreport->users)->name ?: '—' }}</div>
          </div>
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            {{-- Dynamic label: "Retailer" if the rep visited a secondary_customer,
                 "Distributor" for a master_distributor, "Customer" as a neutral fallback.
                 The value comes from VisitReport::getCustomerDisplayNameAttribute()
                 which resolves via check_in.entity_type + entity_id. --}}
            <div class="vr-label">{{ $visitreport->customer_kind }}</div>
            <div class="vr-value">{{ $visitreport->customer_display_name ?: '—' }}</div>
            @if ($visitreport->retailer)
              {{-- Extra line: owner name in small grey under the shop name --}}
              @if ($visitreport->retailer->owner_name && $visitreport->retailer->shop_name && $visitreport->retailer->owner_name !== $visitreport->retailer->shop_name)
                <div style="color:#6c757d; font-size: 0.8rem;">Owner: {{ $visitreport->retailer->owner_name }}</div>
              @endif
              @if ($visitreport->retailer->mobile_number)
                <div style="color:#6c757d; font-size: 0.8rem;">📱 {{ $visitreport->retailer->mobile_number }}</div>
              @endif
            @elseif ($visitreport->distributor)
              @if ($visitreport->distributor->legal_name && $visitreport->distributor->legal_name !== $visitreport->distributor->trade_name)
                <div style="color:#6c757d; font-size: 0.8rem;">Legal: {{ $visitreport->distributor->legal_name }}</div>
              @endif
            @endif
          </div>
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            <div class="vr-label">Visit type</div>
            <div class="vr-value">{{ optional($visitreport->visittypename)->type_name ?: '—' }}</div>
          </div>
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            <div class="vr-label">Created by</div>
            <div class="vr-value">{{ optional($visitreport->createdbyname)->name ?: '—' }}</div>
          </div>
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            <div class="vr-label">Created at</div>
            <div class="vr-value">{{ $visitreport->created_at ? $visitreport->created_at->format('d M Y · H:i') : '—' }}</div>
          </div>
          <div class="col-md-4" style="margin-bottom: 0.75rem;">
            <div class="vr-label">Next visit</div>
            <div class="vr-value">{{ $visitreport->next_visit ?: '—' }}</div>
          </div>
        </div>

        @if ($visitreport->report_title)
          <div style="margin-bottom: 0.75rem;">
            <div class="vr-label">Title</div>
            <div class="vr-value">{{ $visitreport->report_title }}</div>
          </div>
        @endif

        <div class="vr-label">What the rep wrote</div>
        <div class="p-3" style="background:#fafafa; color:#212529; border:1px solid #e0e0e0; border-radius:4px; white-space:pre-wrap; margin-bottom: 1rem;">{{ $visitreport->description ?: '(empty)' }}</div>

        {{-- AI enrichment partial — handles all states (null / pending / done / failed) --}}
        @include('visitreports.partials.ai_enrichment', ['enrichment' => $visitreport->enrichment])
      </div>
    </div>
  </div>
</div>
</div>
</x-app-layout>
