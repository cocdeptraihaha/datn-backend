<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\NotificationLog;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index()
    {
        return response()->json(NotificationLog::paginate(15));
    }

    public function show(NotificationLog $notification)
    {
        return response()->json($notification);
    }
}
