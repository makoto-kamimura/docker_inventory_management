<?php

namespace App\Http\Controllers;

use App\Services\Inventory\Timeseries;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function timeseries(Request $request)
    {
        return Timeseries::build(
            $request->query('period', 'daily'),
            $request->query('group', 'total'),
            $request->query('metric', 'stock'),
        );
    }
}
