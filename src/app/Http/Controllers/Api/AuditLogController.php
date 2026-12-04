<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function __construct(private ReportService $reports)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'event' => ['nullable', 'string', 'max:40'],
            'subject_type' => ['nullable', 'string', 'max:40'],
            'subject_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $today = Carbon::now($this->reports->timezone());
        $from = $data['from'] ?? $today->copy()->subDays(6)->toDateString();
        $to = $data['to'] ?? $today->toDateString();
        [$start, $end] = $this->reports->window($from, $to);

        // عمليات إدارة المنصة (القديمة) مابتظهرش للمحل
        $platformUsers = User::withoutGlobalScopes()->where('is_super_admin', true)->pluck('id')->all();
        $query = AuditLog::query()
            ->where('created_at', '>=', $start->toDateTimeString())->where('created_at', '<', $end->toDateTimeString())
            ->where('event', 'not like', 'platform\\_%')
            ->when($platformUsers, fn ($q) => $q->where(fn ($w) => $w->whereNull('user_id')->orWhereNotIn('user_id', $platformUsers)));

        foreach (['event', 'subject_type', 'subject_id', 'user_id'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['search'])) {
            $query->where('subject_label', 'like', '%' . $data['search'] . '%');
        }

        $page = $query->orderByDesc('id')->paginate($data['per_page'] ?? 50);
        $users = User::withTrashed()->pluck('name', 'id')->all();

        return response()->json([
            'from' => $from, 'to' => $to,
            'data' => $page->getCollection()->map(fn ($l) => [
                'id' => $l->id,
                'event' => $l->event,
                'subject' => $l->subject_type ? ['type' => $l->subject_type, 'id' => $l->subject_id, 'label' => $l->subject_label] : null,
                'user' => $l->user_id ? ['id' => $l->user_id, 'name' => $users[$l->user_id] ?? null] : null,
                'old' => $l->old_values,
                'new' => $l->new_values,
                'note' => $l->note,
                'ip' => $l->ip,
                'created_at' => $l->created_at,
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }
}
