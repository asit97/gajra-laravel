{{--
    AI enrichment banner for a single visit report.

    Expects: $enrichment (App\Models\VisitReportEnrichment|null)

    Design priorities (in order):
      1. Rep/manager sees the score + WHY it is that score, up top.
      2. The sentiment + language + next-action are a compact grid.
      3. Competitors / products / signals are chips in plain English
         (SIGNAL_CONSTANTS translated).
      4. Model/latency are small grey text at the bottom — dev metadata,
         not something a sales manager needs front-and-centre.
--}}

@php
    // Map Python service's SIGNAL_CONSTANTS → human-readable phrases.
    // Unknown signals fall through with ucwords(str_replace('_', ' ', $x)).
    $signalLabels = [
        'ORDER_PLACED'          => 'Order placed',
        'ORDER_DISCUSSED'       => 'Order discussed',
        'COMPETITOR_MENTIONED'  => 'Competitor mentioned',
        'COMPLAINT_RAISED'      => 'Complaint raised',
        'PRICE_OBJECTION'       => 'Price objection',
        'SCHEME_DISCUSSED'      => 'Scheme discussed',
        'FOLLOW_UP_NEEDED'      => 'Follow-up needed',
        'PAYMENT_ISSUE'         => 'Payment issue',
        'STOCK_ISSUE'           => 'Stock issue',
        'LEAD_IDENTIFIED'       => 'New lead identified',
        'PRICING_REQUESTED'     => 'Pricing requested',
        'DEMO_REQUESTED'        => 'Demo requested',
        'WARRANTY_DISCUSSED'    => 'Warranty discussed',
    ];

    $sentimentLabels = [
        'positive' => ['label' => 'Positive',  'emoji' => '🙂', 'color' => '#2e7d32', 'bg' => '#e8f5e9'],
        'neutral'  => ['label' => 'Neutral',   'emoji' => '😐', 'color' => '#546e7a', 'bg' => '#eceff1'],
        'negative' => ['label' => 'Negative',  'emoji' => '🙁', 'color' => '#c62828', 'bg' => '#ffebee'],
        'unknown'  => ['label' => 'Unclear',   'emoji' => '❔', 'color' => '#546e7a', 'bg' => '#eceff1'],
    ];

    $languageLabels = [
        'en'          => 'English',
        'hi'          => 'Hindi',
        'hi-en-mixed' => 'Mixed Hindi + English',
        'unknown'     => 'Unclear',
    ];
@endphp

{{-- ------------- Non-happy-path states ------------- --}}

@if (is_null($enrichment))
    {{-- No enrichment row yet — this is almost always a historical visit from before
         the AI pilot was wired up. Offer a button that fires the same event the
         mobile app fires on new submissions. --}}
    <div class="card mt-3" style="border-left: 4px solid #9e9e9e; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
        <div class="card-body" style="padding: 1rem 1.25rem; color:#212529;">
            <div class="d-flex flex-wrap align-items-center" style="gap: 12px;">
                <div style="flex: 1; min-width: 260px;">
                    <div style="font-weight: 600; color:#4a148c;">✨ AI Insights not generated yet</div>
                    <div style="color:#546e7a; font-size: 0.9rem; margin-top: 2px;">
                        This visit was created before the AI pilot was switched on.
                        You can generate insights on demand — takes about 5–10 seconds.
                    </div>
                </div>
                <form method="POST" action="{{ route('visitreports.generate-insights', $visitreport->id) }}" style="margin: 0;">
                    @csrf
                    <button type="submit"
                            class="btn btn-theme"
                            style="background:#6a1b9a; color:#fff; border:none; padding: 8px 18px; font-weight: 600;">
                        ✨ Generate AI Insights
                    </button>
                </form>
            </div>
        </div>
    </div>

@elseif (in_array($enrichment->status, ['pending', 'processing']))
    {{-- Auto-refresh every 4 seconds while the job is running, so the user never
         has to manually hit reload. meta http-equiv is simple and requires zero JS. --}}
    <meta http-equiv="refresh" content="4">
    <div class="alert alert-info mt-3" style="background:#e3f2fd; color:#0d47a1; border:1px solid #90caf9;">
        <strong>
            <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="vertical-align: -2px; margin-right: 4px;"></span>
            Generating AI insights…
        </strong>
        This usually takes 5–10 seconds. The page will refresh automatically when it's ready.
    </div>

@elseif ($enrichment->status === 'failed')
    <div class="card mt-3" style="border-left: 4px solid #c62828;">
        <div class="card-body" style="padding: 1rem 1.25rem;">
            <div style="font-weight: 600; color:#b71c1c;">AI insights could not be generated.</div>
            <div style="color:#b71c1c; font-size: 0.85rem; margin-top: 4px;">
                {{ \Illuminate\Support\Str::limit($enrichment->error, 300) }}
            </div>
            {{-- Retry button — same event, listener will firstOrCreate the row and
                 re-run the pipeline. --}}
            <form method="POST" action="{{ route('visitreports.generate-insights', $visitreport->id) }}" style="margin-top: 12px;">
                @csrf
                <button type="submit" class="btn btn-sm" style="background:#c62828; color:#fff; border:none; padding: 6px 14px; font-weight: 600;">
                    Try again
                </button>
            </form>
        </div>
    </div>

@else
    {{-- ------------- status === 'done' ------------- --}}

    @php
        $raw        = $enrichment->raw_response ?? [];
        $summary    = $raw['summary']        ?? null;
        $reason     = $raw['quality_reason'] ?? null;
        $needsFup   = $raw['needs_followup'] ?? null;
        $confidence = $raw['confidence']     ?? null;

        $score = (int) ($enrichment->quality_score ?? 0);
        if ($score >= 75)      { $scoreLabel = 'Strong report';       $scoreColor = '#2e7d32'; }
        elseif ($score >= 50)  { $scoreLabel = 'Adequate report';     $scoreColor = '#f57c00'; }
        elseif ($score >= 25)  { $scoreLabel = 'Weak report';         $scoreColor = '#ef6c00'; }
        else                   { $scoreLabel = 'Very weak report';    $scoreColor = '#c62828'; }

        $sent = $sentimentLabels[$enrichment->sentiment ?? 'unknown'] ?? $sentimentLabels['unknown'];
        $lang = $languageLabels[$enrichment->language ?? 'unknown']   ?? ($enrichment->language ?: '—');
    @endphp

    <div class="card mt-4" style="border-left: 4px solid #6a1b9a; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
        <div class="card-header" style="background:#f3e5f5; padding: 0.75rem 1rem;">
            <span style="font-size: 1.05rem; font-weight: 600; color:#4a148c;">
                ✨ AI Insights
            </span>
            <span style="color:#6a1b9a; font-size: 0.85rem; margin-left: 0.5rem;">
                — what Claude pulled out of this visit report
            </span>
        </div>

        <div class="card-body" style="color:#212529;">

            {{-- ─── 1. The headline: quality score + why ─── --}}
            <div style="margin-bottom: 1.25rem;">
                <div style="font-size: 0.8rem; font-weight: 600; text-transform: uppercase; color:#6c757d; letter-spacing: 0.03em;">
                    Report quality
                </div>
                <div class="d-flex align-items-center" style="gap: 12px; margin-top: 6px;">
                    <div style="flex: 1; height: 10px; background:#eee; border-radius: 5px; overflow:hidden;">
                        <div style="width: {{ $score }}%; height: 100%; background: {{ $scoreColor }};"></div>
                    </div>
                    <span style="font-weight: 600; color:{{ $scoreColor }}; font-size: 1rem; min-width: 170px; text-align:right;">
                        {{ $score }} / 100 · {{ $scoreLabel }}
                    </span>
                </div>
                @if ($reason)
                    <div style="margin-top: 6px; color:#424242; font-size: 0.92rem;">
                        <em>Why this score:</em> {{ $reason }}
                    </div>
                @endif
            </div>

            {{-- ─── 2. At-a-glance grid: sentiment, language, next action, follow-up ─── --}}
            <div class="row" style="margin-bottom: 1.25rem;">
                <div class="col-md-3" style="margin-bottom: 0.5rem;">
                    <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600;">Overall tone</div>
                    <div style="display:inline-block; padding: 4px 12px; margin-top: 4px; border-radius: 14px;
                                background:{{ $sent['bg'] }}; color:{{ $sent['color'] }}; font-weight: 600;">
                        {{ $sent['emoji'] }} {{ $sent['label'] }}
                    </div>
                </div>
                <div class="col-md-3" style="margin-bottom: 0.5rem;">
                    <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600;">Language</div>
                    <div style="color:#212529; margin-top: 4px; font-weight: 500;">{{ $lang }}</div>
                </div>
                <div class="col-md-3" style="margin-bottom: 0.5rem;">
                    <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600;">Next action due</div>
                    <div style="color:#212529; margin-top: 4px; font-weight: 500;">
                        {{ $enrichment->next_action_date ? $enrichment->next_action_date->format('d M Y') : '— not specified' }}
                    </div>
                </div>
                <div class="col-md-3" style="margin-bottom: 0.5rem;">
                    <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600;">Needs follow-up?</div>
                    <div style="color:#212529; margin-top: 4px; font-weight: 500;">
                        @if (is_bool($needsFup))
                            {{ $needsFup ? 'Yes' : 'No' }}
                        @else
                            —
                        @endif
                    </div>
                </div>
            </div>

            {{-- ─── 3. Summary in rep's shoes ─── --}}
            @if ($summary)
                <div style="background:#fafafa; border-left: 3px solid #9e9e9e; padding: 10px 14px; margin-bottom: 1.25rem; border-radius: 3px;">
                    <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight: 600; margin-bottom: 4px;">Plain-English summary</div>
                    <div style="color:#212529; line-height: 1.5;">{{ $summary }}</div>
                </div>
            @endif

            {{-- ─── 4. What came up ─── --}}
            <div style="margin-bottom: 0.75rem;">
                <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600; margin-bottom: 4px;">Competitors discussed</div>
                @forelse ($enrichment->competitors ?? [] as $c)
                    <span style="display:inline-block; padding: 3px 10px; margin: 2px 4px 2px 0; border-radius: 12px;
                                 background:#ffebee; color:#c62828; font-size: 0.85rem; font-weight: 500;">
                        {{ $c }}
                    </span>
                @empty
                    <span style="color:#9e9e9e;">None mentioned</span>
                @endforelse
            </div>

            <div style="margin-bottom: 0.75rem;">
                <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600; margin-bottom: 4px;">Products discussed</div>
                @forelse ($enrichment->products ?? [] as $p)
                    <span style="display:inline-block; padding: 3px 10px; margin: 2px 4px 2px 0; border-radius: 12px;
                                 background:#e3f2fd; color:#1565c0; font-size: 0.85rem; font-weight: 500;">
                        {{ $p }}
                    </span>
                @empty
                    <span style="color:#9e9e9e;">None mentioned</span>
                @endforelse
            </div>

            <div style="margin-bottom: 0.75rem;">
                <div style="font-size: 0.75rem; color:#6c757d; text-transform: uppercase; font-weight:600; margin-bottom: 4px;">What happened on the visit</div>
                @forelse ($enrichment->signals ?? [] as $s)
                    @php $label = $signalLabels[$s] ?? ucfirst(strtolower(str_replace('_', ' ', $s))); @endphp
                    <span style="display:inline-block; padding: 3px 10px; margin: 2px 4px 2px 0; border-radius: 12px;
                                 background:#f3e5f5; color:#6a1b9a; font-size: 0.85rem; font-weight: 500;">
                        ● {{ $label }}
                    </span>
                @empty
                    <span style="color:#9e9e9e;">No specific signals detected</span>
                @endforelse
            </div>

            {{-- ─── 5. Tech metadata (demoted to footer) ─── --}}
            <div style="margin-top: 1rem; padding-top: 0.5rem; border-top: 1px solid #eee;
                        font-size: 0.75rem; color:#9e9e9e;">
                Generated by {{ $enrichment->model ?: 'AI model' }}
                @if ($enrichment->latency_ms) · processed in {{ number_format($enrichment->latency_ms / 1000, 1) }} s @endif
                @if (is_numeric($confidence)) · confidence {{ (int) round($confidence * 100) }}% @endif
                · on {{ optional($enrichment->updated_at)->format('d M Y, H:i') ?: '—' }}
            </div>
        </div>
    </div>
@endif
