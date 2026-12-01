<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

class IncidentController extends Controller
{
    /**
     * Display a listing of incidents with filters
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $baseQuery = Incident::with('monitor');

            // Filter by alert_status
            if ($request->filled('alert_status')) {
                $baseQuery->where('alert_status', $request->alert_status);
            }

            // Filter by monitor
            if ($request->filled('monitor_id')) {
                $baseQuery->where('monitor_id', $request->monitor_id);
            }

            // Filter by monitor type
            if ($request->filled('type')) {
                $type = $request->type;
                $baseQuery->whereHas('monitor', function ($q) use ($type) {
                    $q->where('type', $type);
                });
            }

            // Search by monitor name, target, group, description, or acknowledged_by
            if ($request->filled('search')) {
                $search = '%' . strtolower(trim($request->search)) . '%';
                $baseQuery->where(function ($q) use ($search) {
                    $q->whereRaw('LOWER(COALESCE(description, \'\')) LIKE ?', [$search])
                      ->orWhereRaw('LOWER(COALESCE(acknowledged_by, \'\')) LIKE ?', [$search])
                      ->orWhereHas('monitor', function ($mq) use ($search) {
                          $mq->whereRaw('LOWER(COALESCE(name, \'\')) LIKE ?', [$search])
                             ->orWhereRaw('LOWER(COALESCE(target, \'\')) LIKE ?', [$search])
                             ->orWhereRaw('LOWER(COALESCE(group_name, \'\')) LIKE ?', [$search]);
                      });
                });
            }

            // Compute summary stats before status/resolved filter so KPI cards stay informative
            $summaryRows = (clone $baseQuery)->get(['id', 'status', 'resolved', 'started_at', 'ended_at']);
            $resolvedDurations = $summaryRows
                ->filter(fn ($row) => $row->ended_at && $row->started_at)
                ->map(fn ($row) => (int) abs($row->started_at->diffInSeconds($row->ended_at)));

            $summary = [
                'total' => $summaryRows->count(),
                'open' => $summaryRows->where('status', 'open')->count(),
                'pending' => $summaryRows->whereIn('status', ['pending', 'investigating'])->count(),
                'resolved' => $summaryRows->where('status', 'resolved')->count(),
                'ongoing' => $summaryRows->where('resolved', false)->count(),
                'avg_duration_seconds' => $resolvedDurations->count() > 0
                    ? (int) round($resolvedDurations->avg())
                    : null,
            ];

            $query = clone $baseQuery;

            // Filter by status
            if ($request->filled('status')) {
                if ($request->status === 'pending') {
                    $query->whereIn('status', ['pending', 'investigating']);
                } else {
                    $query->where('status', $request->status);
                }
            }

            // Filter by resolved status
            if ($request->has('resolved')) {
                $query->where('resolved', $request->boolean('resolved'));
            }

            // Sorting
            $sort = $request->get('sort', 'date-desc');
            switch ($sort) {
                case 'date-asc':
                    $query->orderBy('started_at', 'asc');
                    break;
                case 'status':
                    $query->orderByRaw("CASE status WHEN 'open' THEN 1 WHEN 'investigating' THEN 2 WHEN 'pending' THEN 3 WHEN 'resolved' THEN 4 ELSE 5 END")
                          ->orderBy('started_at', 'desc');
                    break;
                case 'name':
                    $query->orderBy(
                        Monitor::select('name')->whereColumn('monitors.id', 'incidents.monitor_id')->limit(1),
                        'asc'
                    )->orderBy('started_at', 'desc');
                    break;
                case 'duration':
                    $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
                    if ($driver === 'pgsql') {
                        $query->orderByRaw('EXTRACT(EPOCH FROM (COALESCE(ended_at, CURRENT_TIMESTAMP) - started_at)) DESC');
                    } elseif ($driver === 'sqlite') {
                        $query->orderByRaw("(strftime('%s', COALESCE(ended_at, CURRENT_TIMESTAMP)) - strftime('%s', started_at)) DESC");
                    } else {
                        $query->orderByRaw('TIMESTAMPDIFF(SECOND, started_at, COALESCE(ended_at, CURRENT_TIMESTAMP)) DESC');
                    }
                    break;
                case 'date-desc':
                default:
                    $query->orderBy('started_at', 'desc');
                    break;
            }

            $incidents = $query->paginate($request->get('per_page', 20));

            // Transform the data to include additional fields needed by frontend
            $incidents->getCollection()->transform(function ($incident) {
                $alertLog = $incident->alert_log ?? [];
                $latestNote = null;
                if (is_array($alertLog) && count($alertLog) > 0) {
                    $lastEntry = end($alertLog);
                    $meta = $lastEntry['metadata'] ?? [];
                    $latestNote = $meta['note']
                        ?? $meta['resolution_note']
                        ?? $meta['note_content']
                        ?? $lastEntry['message']
                        ?? null;
                }

                $durationSeconds = $incident->ended_at
                    ? (int) abs($incident->started_at->diffInSeconds($incident->ended_at))
                    : (int) abs($incident->started_at->diffInSeconds(now()));

                return [
                    'id' => $incident->id,
                    'monitor_id' => $incident->monitor_id,
                    'monitor_name' => $incident->monitor?->name,
                    'monitor' => [
                        'id' => $incident->monitor?->id,
                        'name' => $incident->monitor?->name,
                        'target' => $incident->monitor?->target,
                        'type' => $incident->monitor?->type,
                        'port' => $incident->monitor?->port,
                        'group_name' => $incident->monitor?->group_name,
                        'priority' => $incident->monitor?->priority,
                        'last_status' => $incident->monitor?->last_status,
                        'interval_seconds' => $incident->monitor?->interval_seconds,
                        'last_checked_at' => $incident->monitor?->last_checked_at,
                        'consecutive_failures' => $incident->monitor?->consecutive_failures,
                        'error_message' => $incident->monitor?->error_message ?? $incident->monitor?->last_error,
                    ],
                    'started_at' => $incident->started_at,
                    'ended_at' => $incident->ended_at,
                    'resolved_at' => $incident->ended_at,
                    'acknowledged_at' => $incident->acknowledged_at,
                    'acknowledged_by' => $incident->acknowledged_by,
                    'status' => $incident->status ?: 'open',
                    'alert_status' => $incident->alert_status,
                    'resolved' => $incident->resolved,
                    'description' => $incident->description,
                    'error_message' => $incident->monitor?->error_message ?? $incident->monitor?->last_error,
                    'failure_count' => $incident->monitor?->consecutive_failures ?? 0,
                    'last_check_at' => $incident->monitor?->last_checked_at,
                    'duration' => $incident->getDurationAttribute(),
                    'duration_seconds' => $durationSeconds,
                    'latest_note' => $latestNote,
                    'alert_log_count' => is_array($alertLog) ? count($alertLog) : 0,
                    'notes' => [],
                    'alert_log' => $alertLog
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $incidents,
                'summary' => $summary
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch incidents', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch incidents'
            ], 500);
        }
    }

    /**
     * Display the specified incident
     */
    public function show(Incident $incident): JsonResponse
    {
        try {
            $incident->load('monitor');

            $windowStart = $incident->started_at
                ? $incident->started_at->copy()->subMinutes(5)
                : now()->subHour();
            $windowEnd = $incident->ended_at ?? now();

            $windowChecksQuery = MonitorCheck::where('monitor_id', $incident->monitor_id)
                ->where('checked_at', '>=', $windowStart)
                ->where('checked_at', '<=', $windowEnd);

            $allWindowChecks = (clone $windowChecksQuery)
                ->orderBy('checked_at', 'desc')
                ->get(['id', 'monitor_id', 'checked_at', 'status', 'latency_ms', 'http_status', 'error_message', 'response_size', 'region']);

            $downChecks = $allWindowChecks->where('status', 'down')->count();
            $upChecks = $allWindowChecks->where('status', 'up')->count();
            $latencies = $allWindowChecks->pluck('latency_ms')->filter(fn ($v) => $v !== null);

            $httpStatusBreakdown = $allWindowChecks
                ->groupBy(fn ($c) => $c->http_status ? (string) $c->http_status : 'No HTTP Status')
                ->map(fn ($group) => $group->count())
                ->toArray();

            $relatedIncidents = Incident::where('monitor_id', $incident->monitor_id)
                ->where('id', '!=', $incident->id)
                ->orderBy('started_at', 'desc')
                ->limit(5)
                ->get(['id', 'monitor_id', 'started_at', 'ended_at', 'status', 'resolved', 'description', 'acknowledged_by'])
                ->map(function ($rel) {
                    $dur = $rel->ended_at && $rel->started_at
                        ? (int) abs($rel->started_at->diffInSeconds($rel->ended_at))
                        : ($rel->started_at ? (int) abs($rel->started_at->diffInSeconds(now())) : 0);

                    return [
                        'id' => $rel->id,
                        'started_at' => $rel->started_at,
                        'ended_at' => $rel->ended_at,
                        'status' => $rel->status ?: 'open',
                        'resolved' => $rel->resolved,
                        'description' => $rel->description,
                        'acknowledged_by' => $rel->acknowledged_by,
                        'duration_seconds' => $dur,
                    ];
                });

            $durationSeconds = $incident->started_at
                ? (int) abs($incident->started_at->diffInSeconds($incident->ended_at ?? now()))
                : 0;

            $payload = array_merge($incident->toArray(), [
                'resolved_at' => $incident->ended_at,
                'duration_seconds' => $durationSeconds,
                'error_message' => $incident->monitor?->error_message ?? $incident->monitor?->last_error,
                'failure_count' => $incident->monitor?->consecutive_failures ?? 0,
                'last_check_at' => $incident->monitor?->last_checked_at,
                'check_stats' => [
                    'total_checks' => $allWindowChecks->count(),
                    'down_checks' => $downChecks,
                    'up_checks' => $upChecks,
                    'avg_latency_ms' => $latencies->count() > 0 ? round($latencies->avg(), 1) : null,
                    'max_latency_ms' => $latencies->count() > 0 ? round($latencies->max(), 1) : null,
                    'http_statuses' => $httpStatusBreakdown,
                ],
                'checks_during_incident' => $allWindowChecks->take(20)->values(),
                'related_incidents' => $relatedIncidents,
            ]);

            return response()->json([
                'success' => true,
                'data' => $payload
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch incident detail', [
                'incident_id' => $incident->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Incident not found'
            ], 404);
        }
    }

    /**
     * Mark incident as pending (acknowledged but under investigation)
     */
    public function markPending(Incident $incident, Request $request): JsonResponse
    {
        try {
            // Load monitor relationship if not already loaded
            if (!$incident->relationLoaded('monitor')) {
                $incident->load('monitor');
            }
            
            $user = Auth::user();
            
            $incident->update([
                'status' => 'pending',
                'alert_status' => 'acknowledged',
                'acknowledged_at' => now(),
                'acknowledged_by' => $user->name ?? 'System'
            ]);

            // Only log alert if monitor is loaded
            try {
                $incident->logAlert('incident_marked_pending', 'Incident marked as pending for investigation', [
                    'acknowledged_by' => $user->name ?? 'System',
                    'acknowledged_at' => now()->toISOString(),
                    'note' => $request->get('note', 'No additional notes')
                ]);
            } catch (\Exception $logError) {
                Log::warning('Failed to log alert for pending incident', [
                    'incident_id' => $incident->id,
                    'error' => $logError->getMessage()
                ]);
            }

            Log::info('Incident marked as pending', [
                'incident_id' => $incident->id,
                'monitor_id' => $incident->monitor_id,
                'acknowledged_by' => $user->name ?? 'System'
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Incident marked as pending',
                'data' => $incident->fresh(['monitor'])
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to mark incident as pending', [
                'incident_id' => $incident->id ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update incident status: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Mark incident as done (resolved)
     */
    public function markDone(Incident $incident, Request $request): JsonResponse
    {
        try {
            // Load monitor relationship if not already loaded
            if (!$incident->relationLoaded('monitor')) {
                $incident->load('monitor');
            }
            
            $user = Auth::user();
            
            $incident->update([
                'status' => 'resolved',  // Changed from 'solved' to 'resolved' to match database enum
                'resolved' => true,
                'ended_at' => now(),
                'acknowledged_by' => $user->name ?? 'System'
            ]);

            // Only log alert if monitor is loaded
            try {
                $incident->logAlert('incident_marked_solved', 'Incident manually solved', [
                    'solved_by' => $user->name ?? 'System',
                    'solved_at' => now()->toISOString(),
                    'resolution_note' => $request->get('note', 'No resolution notes'),
                    'resolution_method' => 'manual'
                ]);
            } catch (\Exception $logError) {
                Log::warning('Failed to log alert for solved incident', [
                    'incident_id' => $incident->id,
                    'error' => $logError->getMessage()
                ]);
            }

            Log::info('Incident marked as solved', [
                'incident_id' => $incident->id,
                'monitor_id' => $incident->monitor_id,
                'solved_by' => $user->name ?? 'System'
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Incident marked as solved',
                'data' => $incident->fresh(['monitor'])
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to mark incident as solved', [
                'incident_id' => $incident->id ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to solve incident: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get incident alert log
     */
    public function getAlertLog(Incident $incident): JsonResponse
    {
        try {
            return response()->json([
                'success' => true,
                'data' => [
                    'incident_id' => $incident->id,
                    'alert_log' => $incident->alert_log ?? [],
                    'status' => $incident->status,
                    'alert_status' => $incident->alert_status
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch alert log'
            ], 500);
        }
    }

    /**
     * Acknowledge incident (frontend compatibility)
     */
    public function acknowledge(Incident $incident, Request $request): JsonResponse
    {
        return $this->markPending($incident, $request);
    }

    /**
     * Resolve incident (frontend compatibility)
     */
    public function resolve(Incident $incident, Request $request): JsonResponse
    {
        return $this->markDone($incident, $request);
    }

    /**
     * Reopen incident
     */
    public function reopen(Incident $incident, Request $request): JsonResponse
    {
        try {
            // Load monitor relationship if not already loaded
            if (!$incident->relationLoaded('monitor')) {
                $incident->load('monitor');
            }
            
            $user = Auth::user();
            
            $incident->update([
                'status' => 'open',
                'resolved' => false,
                'ended_at' => null,
                'acknowledged_at' => null,
                'acknowledged_by' => null
            ]);

            // Only log alert if monitor is loaded
            try {
                $incident->logAlert('incident_reopened', 'Incident manually reopened', [
                    'reopened_by' => $user->name ?? 'System',
                    'reopened_at' => now()->toISOString(),
                    'reason' => $request->get('reason', 'No reason specified')
                ]);
            } catch (\Exception $logError) {
                Log::warning('Failed to log alert for reopened incident', [
                    'incident_id' => $incident->id,
                    'error' => $logError->getMessage()
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Incident reopened',
                'data' => $incident->fresh(['monitor'])
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to reopen incident', [
                'incident_id' => $incident->id ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to reopen incident: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add note to incident
     */
    public function addNote(Incident $incident, Request $request): JsonResponse
    {
        try {
            // Load monitor relationship if not already loaded
            if (!$incident->relationLoaded('monitor')) {
                $incident->load('monitor');
            }
            
            $content = $request->get('content');
            $user = Auth::user();
            
            if (empty($content)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Note content is required'
                ], 400);
            }
            
            // Only log alert if monitor is loaded
            try {
                $incident->logAlert('note_added', 'Note added to incident', [
                    'note_content' => $content,
                    'added_by' => $user->name ?? 'System',
                    'added_at' => now()->toISOString()
                ]);
            } catch (\Exception $logError) {
                Log::warning('Failed to log alert for note', [
                    'incident_id' => $incident->id,
                    'error' => $logError->getMessage()
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Note added successfully',
                'data' => $incident->fresh(['monitor'])
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to add note', [
                'incident_id' => $incident->id ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to add note: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete an incident
     */
    public function destroy(Incident $incident): JsonResponse
    {
        try {
            Log::info('Deleting incident', [
                'incident_id' => $incident->id,
                'monitor_id' => $incident->monitor_id,
                'status' => $incident->status
            ]);

            // Delete the incident
            $incident->delete();

            return response()->json([
                'success' => true,
                'message' => 'Incident deleted successfully'
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to delete incident', [
                'incident_id' => $incident->id ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete incident: ' . $e->getMessage()
            ], 500);
        }
    }
}
