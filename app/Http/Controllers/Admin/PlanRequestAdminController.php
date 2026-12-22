<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlanRequest;
use Illuminate\Http\Request;

class PlanRequestAdminController extends Controller
{
    private const STATUSES = [
        PlanRequest::STATUS_PENDING => 'Pendiente',
        PlanRequest::STATUS_CONTACTED => 'Contactado',
        PlanRequest::STATUS_APPROVED => 'Aprobado',
        PlanRequest::STATUS_REJECTED => 'Rechazado',
    ];

    public function index(Request $request)
    {
        $status = (string) $request->query('estado', '');

        $requests = PlanRequest::query()
            ->when(array_key_exists($status, self::STATUSES), fn ($query) => $query->where('status', $status))
            ->latest()
            ->get();

        $counts = [
            'all' => PlanRequest::query()->count(),
            'pending' => PlanRequest::query()->where('status', PlanRequest::STATUS_PENDING)->count(),
            'contacted' => PlanRequest::query()->where('status', PlanRequest::STATUS_CONTACTED)->count(),
            'approved' => PlanRequest::query()->where('status', PlanRequest::STATUS_APPROVED)->count(),
            'rejected' => PlanRequest::query()->where('status', PlanRequest::STATUS_REJECTED)->count(),
        ];

        return view('admin.plan_requests.index', [
            'requests' => $requests,
            'counts' => $counts,
            'status' => array_key_exists($status, self::STATUSES) ? $status : '',
            'statuses' => self::STATUSES,
        ]);
    }

    public function update(Request $request, PlanRequest $planRequest)
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', array_keys(self::STATUSES))],
        ], [
            'status.required' => 'Elige un estado para la solicitud.',
            'status.in' => 'El estado seleccionado no es válido.',
        ], [
            'status' => 'estado',
        ]);

        $planRequest->update(['status' => $data['status']]);

        return back()->with('ok', 'Solicitud '.$planRequest->folio().' marcada como '.$planRequest->statusLabel().'.');
    }
}
