<?php

namespace App\DataTables;

use App\Models\VisitReport;
use Yajra\DataTables\Html\Button;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Html\Editor\Editor;
use Yajra\DataTables\Html\Editor\Fields;
use Yajra\DataTables\Services\DataTable;

use Illuminate\Support\Facades\Auth;

class VisitReportDataTable extends DataTable
{
    
    public function dataTable($query)
    {
        return datatables()
            ->eloquent($query)
            ->addIndexColumn()
            ->editColumn('created_at', function($data)
            {
                return isset($data->created_at) ? showdatetimeformat($data->created_at) : '';
            })
            // Resolves retailer/distributor name through check_in.entity_type.
            // Uses the VisitReport::getCustomerDisplayNameAttribute() accessor so
            // the join logic only lives in one place (the model).
            ->addColumn('retailer_name', function ($row) {
                $name = $row->customer_display_name;
                if (!$name) return '<span style="color:#bdbdbd;">—</span>';
                // Tag retailer vs distributor with a tiny coloured pill.
                $kind = $row->customer_kind;
                $color = $kind === 'Retailer' ? '#1565c0' : ($kind === 'Distributor' ? '#6a1b9a' : '#546e7a');
                $bg    = $kind === 'Retailer' ? '#e3f2fd' : ($kind === 'Distributor' ? '#f3e5f5' : '#eceff1');
                return '<div style="line-height:1.35;">'
                     . '<div style="font-weight:500;">' . e($name) . '</div>'
                     . '<span style="display:inline-block; padding:1px 8px; margin-top:2px; border-radius:10px; background:' . $bg . '; color:' . $color . '; font-size:0.7rem; font-weight:600; text-transform:uppercase;">' . e($kind) . '</span>'
                     . '</div>';
            })
            ->addColumn('action', function ($query) {
                    // "View" button → /visitreports/{id} (the detail page with the AI Insights card).
                    // Using url() keeps us compatible regardless of APP_URL / subdirectory hosting.
                    $url = url('visitreports/' . $query->id);
                    return '<div class="btn-group btn-group-sm" role="group" aria-label="Small button group">
                                <a href="' . $url . '" class="btn btn-just-icon btn-theme btn-sm" title="View report">
                                    <i class="material-icons">visibility</i>
                                </a>
                            </div>';
            })
            ->rawColumns(['action', 'retailer_name']);
    }

    /**
     * Get query source of dataTable.
     *
     * @param \App\VisitReport $model
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function query(VisitReport $model)
    {
        $userids = getUsersReportingToAuth();
        // Eager-load retailer/distributor through check_in so the list doesn't
        // trigger N+1 queries when rendering 10/25/100 rows.
        return $model->with('createdbyname','users','customers','visittypename','checkin','retailer','distributor')->whereHas('users',function($query) use($userids){
                                    if(!Auth::user()->hasRole('superadmin') && !Auth::user()->hasRole('Admin'))
                                    {
                                        $query->whereIn('id', $userids);
                                    }
                                })->latest()->newQuery();
    }

    /**
     * Optional method if you want to use html builder.
     *
     * @return \Yajra\DataTables\Html\Builder
     */
    public function html()
    {
        return $this->builder()
                    ->setTableId('visitreport-table')
                    ->columns($this->getColumns())
                    ->minifiedAjax()
                    ->dom('Bfrtip')
                    ->orderBy(1)
                    ->buttons(
                        Button::make('create'),
                        Button::make('export'),
                        Button::make('print'),
                        Button::make('reset'),
                        Button::make('reload')
                    );
    }

    /**
     * Get columns.
     *
     * @return array
     */
    protected function getColumns()
    {
        return [
            Column::computed('action')
                  ->exportable(false)
                  ->printable(false)
                  ->width(60)
                  ->addClass('text-center'),
            Column::make('id'),
            Column::make('add your columns'),
            Column::make('created_at'),
            Column::make('updated_at'),
        ];
    }
}
