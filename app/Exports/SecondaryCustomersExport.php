<?php

namespace App\Exports;

use App\Models\SecondaryCustomer;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Events\AfterSheet;
use Carbon\Carbon;

class SecondaryCustomersExport implements 
    FromCollection, 
    WithHeadings, 
    WithMapping, 
    ShouldAutoSize,
    WithEvents
{
    protected $filters;
    protected $type;

    public function __construct(array $filters, string $type)
    {
        $this->filters = $filters;
        $this->type = $type;
    }

    public function collection()
    {
        $query = SecondaryCustomer::select([
            'id', 'type', 'owner_name', 'shop_name', 'mobile_number',
            'address_line', 'belt_area_market_name',
            'country_id', 'state_id', 'district_id', 'city_id', 'pincode_id', 'beat_id',
            'gps_location', 'gmap', 'distributor_name', 'gst_number', 'pan_number',
            'bank_account_type', 'bank_account_number', 'bank_name', 'ifsc_code',
            'account_holder_name', 'status', 'active', 'agri_distributor',
            'created_by', 'employee_id', 'created_at', 'remark', 'approve_reject_by',
        ])
        ->with([
            'country:id,country_name',
            'state:id,state_name',
            'district:id,district_name',
            'city:id,city_name',
            'pincode:id,pincode',
            'beat:id,beat_name',
            'distributor:id,legal_name',
            'agriDistributor:id,legal_name',
            'approvedBy:id,name',
            'creator:id,name'
        ])
        ->where('type', $this->type);

        // Apply other filters (same as before)
        if (!empty($this->filters['owner_name'])) {
            $query->where('owner_name', 'like', '%' . $this->filters['owner_name'] . '%');
        }
        if (!empty($this->filters['shop_name'])) {
            $query->where('shop_name', 'like', '%' . $this->filters['shop_name'] . '%');
        }
        if (!empty($this->filters['mobile'])) {
            $query->where('mobile_number', 'like', '%' . $this->filters['mobile'] . '%');
        }
        if (!empty($this->filters['beat_id'])) $query->where('beat_id', $this->filters['beat_id']);
        if (!empty($this->filters['state_id'])) $query->where('state_id', $this->filters['state_id']);
        if (!empty($this->filters['city_id'])) $query->where('city_id', $this->filters['city_id']);
        if (!empty($this->filters['status'])) $query->where('status', $this->filters['status']);
        if (!empty($this->filters['active'])) $query->where('active', $this->filters['active']);

        // Date Filters (Safe)
        if (!empty($this->filters['start_date'])) {
            try {
                $start = Carbon::parse($this->filters['start_date'])->startOfDay();
                $query->where('created_at', '>=', $start);
            } catch (\Exception $e) {
                try {
                    $start = Carbon::createFromFormat('d-m-Y', $this->filters['start_date'])->startOfDay();
                    $query->where('created_at', '>=', $start);
                } catch (\Exception $e2) {}
            }
        }

        if (!empty($this->filters['end_date'])) {
            try {
                $end = Carbon::parse($this->filters['end_date'])->endOfDay();
                $query->where('created_at', '<=', $end);
            } catch (\Exception $e) {
                try {
                    $end = Carbon::createFromFormat('d-m-Y', $this->filters['end_date'])->endOfDay();
                    $query->where('created_at', '<=', $end);
                } catch (\Exception $e2) {}
            }
        }

        return $query->get();
    }

    public function headings(): array
    {
        return [
            'Type',
            'Approval Status',
            'Employee Names',           // Changed to plural
            'Branch Name',
            'Shop Name',
            'Owner Name',
            'Mobile Number-1',
            'Mobile Number-2',
            'Mobile Number-3',
            'Mobile Number-4',
            'Mobile Number-5',
            'Domestic Distributor Name',
            'Agri Distributor',
            'Address',
            'Belt/Area/Market Name',
            'Country',
            'State',
            'District',
            'City',
            'Pincode',
            'Beat',
            'Gst Number',
            'Pan Number',
            'Bank Account Type',
            'Bank Account Number',
            'Bank Name',
            'IFSC Code',
            'Account Holder Name',
            'Active Status',
            'GPS Location',
            'Google Map',
            'Created Date',
            'Employee Designations',    // Plural
            'Created By',
            'Approved/Rejected By',
            'Rejected Reason',
            'Retailer ID',
            'Employee Codes',           // Plural - New/Improved column
        ];
    }

    public function map($row): array
    {
        $mobiles = $row->getMobileNumbersAttribute() ?? [];

        // Handle Multiple Employees
        $employeeNames = [];
        $employeeCodes = [];
        $employeeDesignations = [];

        if (!empty($row->employee_id)) {
            $employeeIds = array_filter(array_map('trim', explode(',', $row->employee_id)));

            $employees = \App\Models\User::whereIn('id', $employeeIds)
                ->with(['getbranch', 'getdesignation'])
                ->get();

            foreach ($employees as $emp) {
                $employeeNames[] = Str::title($emp->name ?? '-');
                $employeeCodes[] = $emp->employee_codes ?? '-';
                $employeeDesignations[] = Str::title($emp->getdesignation?->designation_name ?? '-');
            }
        }

        return [
            $row->type ?? '-',
            $row->status ?? '-',
            implode(', ', $employeeNames) ?: '-',           // Multiple Names
            Str::title($row->employee?->getbranch?->branch_name ?? '-'), // Keeping first for branch (or you can change)
            Str::title($row->shop_name ?? '-'),
            Str::title($row->owner_name ?? '-'),

            $mobiles[0] ?? '-',
            $mobiles[1] ?? '-',
            $mobiles[2] ?? '-',
            $mobiles[3] ?? '-',
            $mobiles[4] ?? '-',

            Str::title($row->distributor?->legal_name ?? '-'),
            Str::title($row->agriDistributor?->legal_name ?? '-'),

            Str::title($row->address_line ?? '-'),
            Str::title($row->belt_area_market_name ?? '-'),

            Str::title($row->country?->country_name ?? '-'),
            Str::title($row->state?->state_name ?? '-'),
            Str::title($row->district?->district_name ?? '-'),
            Str::title($row->city?->city_name ?? '-'),
            $row->pincode?->pincode ?? '-',
            Str::title($row->beat?->beat_name ?? '-'),

            $row->gst_number ?? '-',
            $row->pan_number ?? '-',
            Str::title($row->bank_account_type ?? '-'),
            $row->bank_account_number ?? '-',
            Str::title($row->bank_name ?? '-'),
            $row->ifsc_code ?? '-',
            Str::title($row->account_holder_name ?? '-'),

            $row->active === 'Y' ? 'Active' : 'Inactive',

            $row->gps_location ?? '-',
            $row->gmap ?? '-',
            $row->created_at ? $row->created_at->format('d-m-Y') : '-',

            implode(', ', $employeeDesignations) ?: '-',    // Multiple Designations
            Str::title($row->creator?->name ?? '-'),
            Str::title($row->approvedBy?->name ?? '-'),
            $row->remark ?? '-',
            $row->id ?? '-',
            implode(', ', $employeeCodes) ?: '-',           // Multiple Employee Codes
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $event->sheet->getStyle('A1:AL1')->applyFromArray([
                    'font' => ['bold' => true],
                    'fill' => [
                        'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                        'startColor' => ['argb' => 'FFE0E0E0'],
                    ],
                ]);
            },
        ];
    }
}