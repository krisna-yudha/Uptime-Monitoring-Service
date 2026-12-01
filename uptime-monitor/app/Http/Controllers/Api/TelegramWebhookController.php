<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\NotificationChannel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TelegramWebhookController extends Controller
{
    /**
     * Handle incoming webhook from Telegram
     */
    public function webhook(Request $request): JsonResponse
    {
        try {
            $update = $request->all();
            Log::info('Telegram webhook received', ['update' => $update]);

            if (isset($update['message'])) {
                $message = $update['message'];
                $chatId = (string) ($message['chat']['id'] ?? '');
                $text = trim((string) ($message['text'] ?? ''));

                if ($chatId !== '' && str_starts_with($text, '/')) {
                    $this->handleCommand($chatId, $text);
                }
            } elseif (isset($update['callback_query'])) {
                $callbackQuery = $update['callback_query'];
                $chatId = (string) ($callbackQuery['message']['chat']['id'] ?? '');
                $data = (string) ($callbackQuery['data'] ?? '');
                $callbackId = (string) ($callbackQuery['id'] ?? '');

                if ($callbackId !== '') {
                    $this->answerCallback($callbackId);
                }
                if ($chatId !== '') {
                    $this->handleCallback($chatId, $data);
                }
            }

            return response()->json(['ok' => true]);
        } catch (\Exception $e) {
            Log::error('Telegram webhook error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['ok' => false], 500);
        }
    }

    /**
     * Handle inline keyboard callbacks
     */
    private function handleCallback(string $chatId, string $data): void
    {
        Log::info('Handling callback', ['chat_id' => $chatId, 'data' => $data]);

        $parts = explode(':', $data, 2);
        $action = $parts[0];
        $param = $parts[1] ?? '';

        switch ($action) {
            case 'status':
                $page = is_numeric($param) ? (int) $param : 0;
                $this->sendStatus($chatId, $page);
                break;
            case 'monitors':
                $this->sendMonitors($chatId);
                break;
            case 'monitor':
                $this->sendMonitorDetail($chatId, $param);
                break;
            case 'groups':
                $page = is_numeric($param) ? (int) $param : 0;
                $this->sendMonitorGroups($chatId, $page);
                break;
            case 'groupm':
                $this->sendGroupByMonitorId($chatId, $param);
                break;
            case 'group':
                $this->sendGroupMonitors($chatId, $param);
                break;
            case 'incidents':
                $this->sendIncidents($chatId, $param);
                break;
            case 'incident':
                $this->sendIncidentDetail($chatId, $param);
                break;
            case 'uptime':
                $this->sendUptime($chatId);
                break;
            case 'help':
                $this->sendHelp($chatId);
                break;
            default:
                $this->sendMessage($chatId, "⚠️ Aksi tidak dikenali: <code>" . $this->e($action) . "</code>");
        }
    }

    /**
     * Handle Telegram commands
     */
    private function handleCommand(string $chatId, string $command): void
    {
        $parts = explode(' ', trim($command), 2);
        $rawCmd = strtolower($parts[0]);
        $cmd = explode('@', $rawCmd, 2)[0];
        $args = trim($parts[1] ?? '');

        Log::info('Handling Telegram command', ['chat_id' => $chatId, 'command' => $cmd, 'args' => $args]);

        switch ($cmd) {
            case '/start':
                $this->sendStart($chatId);
                break;
            case '/help':
                $this->sendHelp($chatId);
                break;
            case '/status':
                $page = is_numeric($args) ? max(0, (int) $args - 1) : 0;
                $this->sendStatus($chatId, $page);
                break;
            case '/incidents':
                $this->sendIncidents($chatId, $args);
                break;
            case '/incident':
                $this->sendIncidentDetail($chatId, $args);
                break;
            case '/monitors':
                $this->sendMonitors($chatId);
                break;
            case '/monitor':
                $this->sendMonitorDetail($chatId, $args);
                break;
            case '/groups':
                $this->sendMonitorGroups($chatId);
                break;
            case '/group':
                $this->sendGroupMonitors($chatId, $args);
                break;
            case '/search':
                $this->searchMonitors($chatId, $args);
                break;
            case '/subscribe':
                $this->subscribe($chatId);
                break;
            case '/unsubscribe':
                $this->unsubscribe($chatId);
                break;
            case '/uptime':
                $this->sendUptime($chatId);
                break;
            case '/ping':
                $this->sendPing($chatId);
                break;
            default:
                $this->sendUnknownCommand($chatId);
        }
    }

    private function sendStart(string $chatId): void
    {
        $lines = [
            "🤖 <b>Uptime Monitor Bot</b>",
            "Pantau status layanan, insiden, dan statistik uptime secara langsung.",
            "",
            "<b>Perintah Utama</b>",
            "• <code>/status</code> — Status kesehatan per group",
            "• <code>/monitors</code> — Ringkasan semua monitor",
            "• <code>/groups</code> — Daftar group monitor",
            "• <code>/incidents</code> — Laporan &amp; filter insiden",
            "• <code>/uptime</code> — Statistik uptime 24 jam",
            "• <code>/help</code> — Daftar perintah lengkap",
            "",
            "🆔 Chat ID: <code>" . $this->e($chatId) . "</code>",
        ];

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                    ['text' => '🚨 Insiden', 'callback_data' => 'incidents'],
                ],
                [
                    ['text' => '📁 Groups', 'callback_data' => 'groups'],
                    ['text' => '📈 Uptime 24h', 'callback_data' => 'uptime'],
                ],
                [
                    ['text' => '📋 Monitors', 'callback_data' => 'monitors'],
                    ['text' => '❓ Bantuan', 'callback_data' => 'help'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendHelp(string $chatId): void
    {
        $lines = [
            "❓ <b>Panduan Perintah Bot</b>",
            "",
            "<b>Monitoring</b>",
            "• <code>/status</code> — Status monitor per group",
            "• <code>/monitors</code> — Ringkasan total monitor",
            "• <code>/groups</code> — Daftar semua group",
            "• <code>/uptime</code> — Statistik uptime 24 jam",
            "• <code>/ping</code> — Cek koneksi bot &amp; database",
            "",
            "<b>Pencarian &amp; Detail</b>",
            "• <code>/search api</code> — Cari monitor",
            "• <code>/monitor API Server</code> — Detail monitor",
            "• <code>/group Production</code> — Monitor per group",
            "",
            "<b>Insiden</b>",
            "• <code>/incidents</code> — Menu filter insiden",
            "• <code>/incidents open</code> — Insiden sedang down",
            "• <code>/incidents pending</code> — Sedang ditangani",
            "• <code>/incidents resolved</code> — Sudah selesai",
            "• <code>/incident 50</code> — Detail insiden #50",
            "",
            "<b>Pengaturan</b>",
            "• <code>/subscribe</code> / <code>/unsubscribe</code>",
        ];

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                    ['text' => '🚨 Insiden', 'callback_data' => 'incidents'],
                ],
                [
                    ['text' => '📁 Groups', 'callback_data' => 'groups'],
                    ['text' => '📈 Uptime 24h', 'callback_data' => 'uptime'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendStatus(string $chatId, int $page = 0): void
    {
        $allMonitors = Monitor::where('enabled', true)->get();

        if ($allMonitors->isEmpty()) {
            $this->sendMessage($chatId, "ℹ️ Belum ada monitor aktif yang terdaftar.");
            return;
        }

        $grouped = $allMonitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');

        $sortedGroups = $grouped->sortByDesc(function ($groupMonitors) {
            return $groupMonitors->where('last_status', 'down')->count();
        });

        $totalMonitors = $allMonitors->count();
        $totalUp = $allMonitors->where('last_status', 'up')->count();
        $totalDown = $allMonitors->where('last_status', 'down')->count();
        $totalUnknown = $totalMonitors - $totalUp - $totalDown;
        $totalGroups = $grouped->count();
        $activeIncidents = Incident::where('resolved', false)->count();

        $perPage = 10;
        $totalPages = max(1, (int) ceil($totalGroups / $perPage));
        $currentPage = max(0, min($page, $totalPages - 1));
        $offset = $currentPage * $perPage;
        $pageGroups = $sortedGroups->slice($offset, $perPage, true);

        $overallHealth = $totalMonitors > 0 ? ($totalUp / $totalMonitors) * 100 : 0;
        $overallDot = $totalDown > 0 ? '🔴' : ($overallHealth >= 95 ? '🟢' : '🟡');

        $lines = [
            "📊 <b>Status Sistem</b>",
            "<i>" . now()->format('d M Y, H:i') . " WIB</i>",
            "",
            "{$overallDot} <b>Ringkasan:</b> {$totalUp}/{$totalMonitors} Up · {$totalDown} Down" . ($totalUnknown > 0 ? " · {$totalUnknown} Unknown" : ""),
            "• Kesehatan: <b>" . number_format($overallHealth, 1) . "%</b> · Group: {$totalGroups} · Insiden Aktif: <b>{$activeIncidents}</b>",
        ];

        if ($totalPages > 1) {
            $lines[] = "• Halaman " . ($currentPage + 1) . " dari {$totalPages}";
        }

        $lines[] = "";
        $lines[] = "<b>Detail per Group</b>";

        foreach ($pageGroups as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $downMonitors = $groupMonitors->where('last_status', 'down');
            $down = $downMonitors->count();
            $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;

            $dot = $down > 0 ? '🔴' : ($healthPercent >= 95 ? '🟢' : ($healthPercent >= 80 ? '🟡' : '🔴'));

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b> — {$up}/{$total} Up (" . number_format($healthPercent, 1) . "%)";

            if ($down > 0) {
                $downNames = $downMonitors->take(3)->map(fn ($m) => $this->e($m->name))->implode(', ');
                $extra = $down > 3 ? " +" . ($down - 3) . " lainnya" : '';
                $lines[] = "   ↳ Down: <code>{$downNames}</code>{$extra}";
            }
        }

        $lines[] = "";
        $lines[] = "💡 Ketik <code>/group nama</code> untuk detail monitor di group.";

        $keyboard = ['inline_keyboard' => []];
        if ($totalPages > 1) {
            $nav = [];
            if ($currentPage > 0) {
                $nav[] = ['text' => '⬅️ Prev', 'callback_data' => 'status:' . ($currentPage - 1)];
            }
            if ($currentPage < $totalPages - 1) {
                $nav[] = ['text' => 'Next ➡️', 'callback_data' => 'status:' . ($currentPage + 1)];
            }
            if (!empty($nav)) {
                $keyboard['inline_keyboard'][] = $nav;
            }
        }

        $keyboard['inline_keyboard'][] = [
            ['text' => '🔄 Refresh', 'callback_data' => 'status:' . $currentPage],
            ['text' => '📁 Groups', 'callback_data' => 'groups'],
        ];
        $keyboard['inline_keyboard'][] = [
            ['text' => '🚨 Insiden Open', 'callback_data' => 'incidents:open'],
            ['text' => '📈 Uptime 24h', 'callback_data' => 'uptime'],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendIncidents(string $chatId, string $filter = ''): void
    {
        $cleanFilter = strtolower(trim($filter));

        if ($cleanFilter === '') {
            $openCount = Incident::where('status', 'open')->count();
            $pendingCount = Incident::whereIn('status', ['pending', 'investigating'])->count();
            $resolvedCount = Incident::where('status', 'resolved')->count();
            $todayCount = Incident::whereDate('started_at', today())->count();

            $lines = [
                "🚨 <b>Laporan Insiden</b>",
                "",
                "• 🔴 Open (Down): <b>{$openCount}</b>",
                "• 🟡 Ditangani: <b>{$pendingCount}</b>",
                "• 🟢 Selesai: <b>{$resolvedCount}</b>",
                "• 📅 Hari Ini: <b>{$todayCount}</b>",
                "",
                "Pilih filter di bawah atau ketik:",
                "<code>/incidents open</code> · <code>/incidents pending</code> · <code>/incidents resolved</code>",
                "<code>/incident &lt;id&gt;</code> untuk melihat detail lengkap 1 insiden.",
            ];

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => "🔴 Open ({$openCount})", 'callback_data' => 'incidents:open'],
                        ['text' => "🟡 Ditangani ({$pendingCount})", 'callback_data' => 'incidents:pending'],
                    ],
                    [
                        ['text' => '🟢 Selesai', 'callback_data' => 'incidents:resolved'],
                        ['text' => '📅 Hari Ini', 'callback_data' => 'incidents:today'],
                    ],
                    [
                        ['text' => '📋 Semua (Terbaru)', 'callback_data' => 'incidents:all'],
                        ['text' => '📊 Status', 'callback_data' => 'status'],
                    ],
                ],
            ];

            $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
            return;
        }

        $query = Incident::with('monitor')->orderBy('started_at', 'desc');

        switch ($cleanFilter) {
            case 'open':
                $query->where('status', 'open');
                $filterText = 'Open (Down)';
                break;
            case 'pending':
                $query->whereIn('status', ['pending', 'investigating']);
                $filterText = 'Ditangani';
                break;
            case 'resolved':
                $query->where('status', 'resolved');
                $filterText = 'Selesai';
                break;
            case 'today':
                $query->whereDate('started_at', today());
                $filterText = 'Hari Ini';
                break;
            case 'week':
                $query->where('started_at', '>=', now()->subWeek());
                $filterText = '7 Hari Terakhir';
                break;
            default:
                $filterText = 'Semua Terbaru';
                break;
        }

        $total = (clone $query)->count();
        $incidents = $query->limit(6)->get();

        if ($incidents->isEmpty()) {
            $msg = "✅ Tidak ada insiden untuk filter <b>" . $this->e($filterText) . "</b>.";
            $this->sendMessage($chatId, $msg, [
                'inline_keyboard' => [
                    [
                        ['text' => '📋 Semua Insiden', 'callback_data' => 'incidents:all'],
                        ['text' => '🔙 Menu Filter', 'callback_data' => 'incidents'],
                    ],
                ],
            ]);
            return;
        }

        $lines = [
            "🚨 <b>Daftar Insiden — " . $this->e($filterText) . "</b>",
            "<i>Menampilkan {$incidents->count()} dari {$total} insiden</i>",
            "",
        ];

        $detailButtons = [];

        foreach ($incidents as $index => $incident) {
            $num = $index + 1;
            $status = $incident->status ?: 'open';
            $statusBadge = match ($status) {
                'open' => '🔴 DOWN',
                'pending', 'investigating' => '🟡 DITANGANI',
                'resolved' => '🟢 SELESAI',
                default => '⚪ ' . strtoupper($status),
            };

            $monitorName = $this->e($incident->monitor?->name ?? "Monitor #{$incident->monitor_id}");
            $group = $this->e($incident->monitor?->group_name ?: 'Uncategorized');
            $type = strtoupper((string) ($incident->monitor?->type ?? 'http'));

            $startedAt = Carbon::parse($incident->started_at);
            $endedRaw = $incident->ended_at ?? null;

            if ($endedRaw) {
                $endedAt = Carbon::parse($endedRaw);
                $durationSeconds = $this->diffSecondsAbs($startedAt, $endedAt);
                $durationText = $this->formatDuration($durationSeconds);
                $timeLine = $startedAt->format('d/m H:i') . " – " . $endedAt->format('H:i') . " (<b>{$durationText}</b>)";
            } else {
                $durationSeconds = $this->diffSecondsAbs($startedAt, now());
                $durationText = $this->formatDuration($durationSeconds);
                $timeLine = $startedAt->format('d/m H:i') . " · Berlangsung <b>{$durationText}</b>";
            }

            $lines[] = "<b>{$num}. {$monitorName}</b> (#{$incident->id}) · {$statusBadge}";
            $lines[] = "   📁 {$group} · {$type}";
            $lines[] = "   🕒 {$timeLine}";

            if ($incident->acknowledged_by) {
                $lines[] = "   👤 PIC: " . $this->e($incident->acknowledged_by);
            }

            $rawReason = $incident->description ?: $incident->monitor?->error_message ?: $incident->monitor?->last_error;
            $cleanReason = $this->cleanReason($rawReason, 85);
            if ($cleanReason !== '') {
                $lines[] = "   💬 <i>" . $this->e($cleanReason) . "</i>";
            }
            $lines[] = "";

            if ($index < 4) {
                $detailButtons[] = [
                    'text' => "Detail #{$incident->id}",
                    'callback_data' => "incident:{$incident->id}",
                ];
            }
        }

        $lines[] = "💡 Pilih tombol detail di bawah atau ketik <code>/incident &lt;id&gt;</code>.";

        $keyboardRows = [];
        for ($i = 0; $i < count($detailButtons); $i += 2) {
            $row = [$detailButtons[$i]];
            if (isset($detailButtons[$i + 1])) {
                $row[] = $detailButtons[$i + 1];
            }
            $keyboardRows[] = $row;
        }
        $keyboardRows[] = [
            ['text' => '🔴 Open', 'callback_data' => 'incidents:open'],
            ['text' => '🟡 Ditangani', 'callback_data' => 'incidents:pending'],
            ['text' => '🟢 Selesai', 'callback_data' => 'incidents:resolved'],
        ];
        $keyboardRows[] = [
            ['text' => '🔄 Refresh', 'callback_data' => 'incidents:' . $cleanFilter],
            ['text' => '📋 Menu Filter', 'callback_data' => 'incidents'],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), ['inline_keyboard' => $keyboardRows]);
    }

    private function sendIncidentDetail(string $chatId, string $idInput): void
    {
        $cleanId = trim(ltrim($idInput, '#'));
        if ($cleanId === '' || !ctype_digit($cleanId)) {
            $this->sendMessage($chatId, "Masukkan ID insiden yang valid.\nContoh: <code>/incident 50</code>");
            return;
        }

        $incident = Incident::with('monitor')->find((int) $cleanId);
        if (!$incident) {
            $this->sendMessage($chatId, "⚠️ Insiden <code>#{$this->e($cleanId)}</code> tidak ditemukan.");
            return;
        }

        $status = $incident->status ?: 'open';
        $statusLabel = match ($status) {
            'open' => '🔴 DOWN (Open)',
            'pending', 'investigating' => '🟡 DITANGANI',
            'resolved' => '🟢 SELESAI',
            default => strtoupper($status),
        };

        $startedAt = Carbon::parse($incident->started_at);
        $endedAt = $incident->ended_at ? Carbon::parse($incident->ended_at) : null;
        $durationText = $this->formatDuration($this->diffSecondsAbs($startedAt, $endedAt ?? now()));

        $monitorName = $this->e($incident->monitor?->name ?? "Monitor #{$incident->monitor_id}");
        $group = $this->e($incident->monitor?->group_name ?: 'Uncategorized');
        $type = strtoupper((string) ($incident->monitor?->type ?? 'http'));
        $target = $this->e((string) ($incident->monitor?->target ?? '-'));

        $lines = [
            "🔎 <b>Detail Insiden #{$incident->id}</b>",
            "",
            "<b>Monitor:</b> {$monitorName}",
            "<b>Group:</b> {$group} · <b>Tipe:</b> {$type}",
            "<b>Target:</b> <code>{$target}</code>",
            "",
            "<b>Ringkasan</b>",
            "• Status: <b>{$statusLabel}</b>",
            "• Alert Status: " . $this->e($incident->alert_status ?: 'none'),
            "• Mulai: " . $startedAt->format('d M Y, H:i:s') . " WIB",
            "• Selesai: " . ($endedAt ? $endedAt->format('d M Y, H:i:s') . " WIB" : "Masih berlangsung"),
            "• Durasi: <b>{$durationText}</b>",
        ];

        if ($incident->acknowledged_by || $incident->acknowledged_at) {
            $ackAt = $incident->acknowledged_at ? Carbon::parse($incident->acknowledged_at)->format('d M H:i') : '-';
            $lines[] = "• PIC: <b>" . $this->e($incident->acknowledged_by ?: '-') . "</b> ({$ackAt})";
        }

        $cleanDesc = $this->cleanReason($incident->description, 240);
        if ($cleanDesc !== '') {
            $lines[] = "";
            $lines[] = "<b>Penyebab / Deskripsi</b>";
            $lines[] = "<i>" . $this->e($cleanDesc) . "</i>";
        }

        $lastErr = $this->cleanReason($incident->monitor?->error_message ?? $incident->monitor?->last_error, 240);
        if ($lastErr !== '' && $lastErr !== $cleanDesc) {
            $lines[] = "";
            $lines[] = "<b>Error Terakhir Monitor</b>";
            $lines[] = "<code>" . $this->e($lastErr) . "</code>";
        }

        $logs = is_array($incident->alert_log) ? $incident->alert_log : [];
        if (!empty($logs)) {
            $lines[] = "";
            $lines[] = "<b>Aktivitas Terbaru (" . count($logs) . " entri)</b>";
            foreach (array_slice(array_reverse($logs), 0, 3) as $entry) {
                $ts = isset($entry['timestamp']) ? Carbon::parse($entry['timestamp'])->format('d/m H:i') : '-';
                $msg = $this->e(Str::limit((string) ($entry['message'] ?? '-'), 85));
                $meta = $entry['metadata'] ?? [];
                $note = $meta['note'] ?? $meta['resolution_note'] ?? $meta['note_content'] ?? null;
                $lines[] = "• [{$ts}] {$msg}";
                if ($note && $note !== 'No additional notes' && $note !== 'No resolution notes') {
                    $lines[] = "  ↳ Catatan: <i>" . $this->e(Str::limit((string) $note, 85)) . "</i>";
                }
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔄 Refresh', 'callback_data' => "incident:{$incident->id}"],
                    ['text' => '🖥️ Detail Monitor', 'callback_data' => "monitor:{$incident->monitor_id}"],
                ],
                [
                    ['text' => '🚨 Insiden Open', 'callback_data' => 'incidents:open'],
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendMonitors(string $chatId): void
    {
        $monitors = Monitor::all();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "ℹ️ Belum ada monitor yang terdaftar.");
            return;
        }

        $grouped = $monitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');

        $totalMonitors = $monitors->count();
        $totalEnabled = $monitors->where('enabled', true)->count();
        $totalPaused = $totalMonitors - $totalEnabled;
        $totalUp = $monitors->where('last_status', 'up')->count();
        $totalDown = $monitors->where('last_status', 'down')->count();

        $lines = [
            "📋 <b>Ringkasan Monitor</b>",
            "• Total: <b>{$totalMonitors}</b> ({$totalEnabled} aktif, {$totalPaused} nonaktif)",
            "• Live: 🟢 <b>{$totalUp}</b> Up · 🔴 <b>{$totalDown}</b> Down · {$grouped->count()} Group",
            "",
            "<b>Daftar Group</b>",
        ];

        foreach ($grouped as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $down = $groupMonitors->where('last_status', 'down')->count();
            $dot = $down > 0 ? '🔴' : ($up === $total ? '🟢' : '🟡');

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b> — {$up}/{$total} Up" . ($down > 0 ? " ({$down} Down)" : "");
        }

        $lines[] = "";
        $lines[] = "💡 Ketik <code>/group nama</code> atau <code>/monitor nama</code> untuk detail.";

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '📁 Groups', 'callback_data' => 'groups'],
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                ],
                [
                    ['text' => '🔄 Refresh', 'callback_data' => 'monitors'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendUptime(string $chatId): void
    {
        $monitors = Monitor::where('enabled', true)->get();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "ℹ️ Tidak ada monitor aktif.");
            return;
        }

        $totalUptime = 0.0;
        $count = 0;
        $poor = [];
        $warning = [];
        $goodCount = 0;
        $excellentCount = 0;

        foreach ($monitors as $monitor) {
            $uptime = $this->calculateMonitorUptime($monitor);
            if ($uptime < 90) {
                $poor[] = ['name' => $monitor->name, 'uptime' => $uptime];
            } elseif ($uptime < 95) {
                $warning[] = ['name' => $monitor->name, 'uptime' => $uptime];
            } elseif ($uptime < 99) {
                $goodCount++;
            } else {
                $excellentCount++;
            }

            $totalUptime += $uptime;
            $count++;
        }

        $avgUptime = $count > 0 ? $totalUptime / $count : 0;
        $avgDot = $avgUptime >= 95 ? '🟢' : ($avgUptime >= 90 ? '🟡' : '🔴');

        $lines = [
            "📈 <b>Statistik Uptime (24 Jam)</b>",
            "",
            "{$avgDot} Rata-rata: <b>" . number_format($avgUptime, 2) . "%</b> ({$count} monitor aktif)",
            "• Prima (≥ 99%): <b>{$excellentCount}</b>",
            "• Baik (95–98.9%): <b>{$goodCount}</b>",
            "• Peringatan (90–94.9%): <b>" . count($warning) . "</b>",
            "• Kritis (&lt; 90%): <b>" . count($poor) . "</b>",
        ];

        if (!empty($poor)) {
            $lines[] = "";
            $lines[] = "🔴 <b>Perlu Perhatian (&lt; 90%)</b>";
            foreach (array_slice($poor, 0, 8) as $m) {
                $lines[] = "• " . $this->e($m['name']) . ": <b>" . number_format($m['uptime'], 2) . "%</b>";
            }
        }

        if (!empty($warning)) {
            $lines[] = "";
            $lines[] = "🟡 <b>Peringatan (90–94.9%)</b>";
            foreach (array_slice($warning, 0, 8) as $m) {
                $lines[] = "• " . $this->e($m['name']) . ": <b>" . number_format($m['uptime'], 2) . "%</b>";
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔄 Refresh', 'callback_data' => 'uptime'],
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                ],
                [
                    ['text' => '📁 Groups', 'callback_data' => 'groups'],
                    ['text' => '🚨 Insiden', 'callback_data' => 'incidents'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    /**
     * Calculate 24h uptime percentage accurately from MonitorCheck or Incident history.
     */
    private function calculateMonitorUptime(Monitor $monitor): float
    {
        $last24Hours = now()->subDay();

        $totalChecks = MonitorCheck::where('monitor_id', $monitor->id)
            ->where('checked_at', '>=', $last24Hours)
            ->count();

        if ($totalChecks > 0) {
            $upChecks = MonitorCheck::where('monitor_id', $monitor->id)
                ->where('checked_at', '>=', $last24Hours)
                ->where('status', 'up')
                ->count();

            return round(($upChecks / $totalChecks) * 100, 2);
        }

        $incidents = Incident::where('monitor_id', $monitor->id)
            ->where(function ($q) use ($last24Hours) {
                $q->where('started_at', '>=', $last24Hours)
                  ->orWhereNull('ended_at')
                  ->orWhere('ended_at', '>=', $last24Hours);
            })
            ->get();

        if ($incidents->isEmpty()) {
            return $monitor->last_status === 'down' ? 0.0 : 100.0;
        }

        $totalDowntimeSeconds = 0;
        foreach ($incidents as $incident) {
            $startedAt = Carbon::parse($incident->started_at)->max($last24Hours);
            $endedAt = $incident->ended_at ? Carbon::parse($incident->ended_at) : now();
            if ($endedAt->greaterThan($startedAt)) {
                $totalDowntimeSeconds += $this->diffSecondsAbs($startedAt, $endedAt);
            }
        }

        $uptimeSeconds = max(0, 86400 - $totalDowntimeSeconds);
        return round(($uptimeSeconds / 86400) * 100, 2);
    }

    private function sendMonitorGroups(string $chatId, int $page = 0): void
    {
        $monitors = Monitor::all();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "ℹ️ Belum ada monitor yang terdaftar.");
            return;
        }

        $grouped = $monitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');
        $totalGroups = $grouped->count();
        $perPage = 10;
        $totalPages = max(1, (int) ceil($totalGroups / $perPage));
        $currentPage = max(0, min($page, $totalPages - 1));
        $pageGroups = $grouped->slice($currentPage * $perPage, $perPage, true);

        $lines = [
            "📁 <b>Daftar Group Monitor</b> ({$totalGroups} group)" . ($totalPages > 1 ? " · Hal. " . ($currentPage + 1) . "/{$totalPages}" : ""),
            "",
        ];

        $buttons = [];

        foreach ($pageGroups as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $down = $groupMonitors->where('last_status', 'down')->count();
            $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;
            $dot = $down > 0 ? '🔴' : ($healthPercent >= 95 ? '🟢' : '🟡');

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b> — {$up}/{$total} Up (" . number_format($healthPercent, 1) . "%)";

            $firstId = $groupMonitors->first()->id;
            $buttons[] = [
                'text' => Str::limit((string) $groupName, 20) . " ({$up}/{$total})",
                'callback_data' => "groupm:{$firstId}",
            ];
        }

        $lines[] = "";
        $lines[] = "💡 Pilih tombol di bawah atau ketik <code>/group nama</code>.";

        $keyboard = ['inline_keyboard' => []];
        for ($i = 0; $i < count($buttons); $i += 2) {
            $row = [$buttons[$i]];
            if (isset($buttons[$i + 1])) {
                $row[] = $buttons[$i + 1];
            }
            $keyboard['inline_keyboard'][] = $row;
        }

        if ($totalPages > 1) {
            $nav = [];
            if ($currentPage > 0) {
                $nav[] = ['text' => '⬅️ Prev', 'callback_data' => 'groups:' . ($currentPage - 1)];
            }
            if ($currentPage < $totalPages - 1) {
                $nav[] = ['text' => 'Next ➡️', 'callback_data' => 'groups:' . ($currentPage + 1)];
            }
            if (!empty($nav)) {
                $keyboard['inline_keyboard'][] = $nav;
            }
        }

        $keyboard['inline_keyboard'][] = [
            ['text' => '🔄 Refresh', 'callback_data' => 'groups:' . $currentPage],
            ['text' => '📊 Status', 'callback_data' => 'status'],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendGroupByMonitorId(string $chatId, string $monitorId): void
    {
        if (!ctype_digit(trim($monitorId))) {
            $this->sendMessage($chatId, "⚠️ Group tidak valid.");
            return;
        }

        $monitor = Monitor::find((int) $monitorId, ['id', 'group_name']);
        if (!$monitor) {
            $this->sendMessage($chatId, "⚠️ Data monitor/group tidak ditemukan.");
            return;
        }

        $groupName = $monitor->group_name ?: 'Uncategorized';
        $this->sendGroupMonitors($chatId, $groupName, true);
    }

    private function sendGroupMonitors(string $chatId, string $groupName, bool $exact = false): void
    {
        $cleanName = trim(str_replace(['{', '}', '[', ']', '(', ')'], '', $groupName));

        if ($cleanName === '') {
            $this->sendMessage($chatId, "Masukkan nama group.\nContoh: <code>/group Production</code>");
            return;
        }

        if (strtolower($cleanName) === 'uncategorized') {
            $monitors = Monitor::whereNull('group_name')->orWhere('group_name', '')->get();
        } elseif ($exact) {
            $monitors = Monitor::where('group_name', $cleanName)->get();
        } else {
            $monitors = Monitor::whereRaw('LOWER(group_name) LIKE LOWER(?)', ["%{$cleanName}%"])->get();
        }

        if ($monitors->isEmpty()) {
            $availableGroups = Monitor::select('group_name')
                ->distinct()
                ->whereNotNull('group_name')
                ->limit(6)
                ->pluck('group_name')
                ->toArray();

            $lines = ["⚠️ Group tidak ditemukan: <code>" . $this->e($cleanName) . "</code>"];
            if (!empty($availableGroups)) {
                $lines[] = "";
                $lines[] = "<b>Group tersedia:</b>";
                foreach ($availableGroups as $group) {
                    $lines[] = "• <code>" . $this->e($group) . "</code>";
                }
            }
            $this->sendMessage($chatId, implode("\n", $lines));
            return;
        }

        $actualGroup = $monitors->first()->group_name ?: 'Uncategorized';
        $firstMonitorId = $monitors->first()->id;
        $up = $monitors->where('last_status', 'up')->count();
        $down = $monitors->where('last_status', 'down')->count();
        $total = $monitors->count();
        $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;

        $lines = [
            "📁 <b>Group: " . $this->e($actualGroup) . "</b>",
            "{$up}/{$total} Up · {$down} Down · Health " . number_format($healthPercent, 1) . "%",
            "",
        ];

        $detailButtons = [];

        foreach ($monitors->take(12) as $idx => $monitor) {
            $status = $monitor->last_status ?? 'unknown';
            $dot = !$monitor->enabled ? '⏸' : ($status === 'up' ? '🟢' : ($status === 'down' ? '🔴' : '⚪'));
            $type = strtoupper((string) $monitor->type);
            $check = MonitorCheck::where('monitor_id', $monitor->id)
                ->orderBy('checked_at', 'desc')
                ->first(['latency_ms', 'http_status']);
            $uptime = $this->calculateMonitorUptime($monitor);

            $latencyStr = $check?->latency_ms !== null ? "{$check->latency_ms} ms" : '-';
            $httpStr = $check?->http_status ? "HTTP {$check->http_status}" : null;
            $lastCheckStr = $monitor->last_checked_at
                ? Carbon::parse($monitor->last_checked_at)->diffForHumans()
                : 'belum dicek';

            $lines[] = "{$dot} <b>" . $this->e($monitor->name) . "</b> (" . ($monitor->enabled ? strtoupper($status) : 'PAUSED') . ")";
            $metrics = ["{$type}", "Uptime {$uptime}%", "Latency {$latencyStr}"];
            if ($httpStr) {
                $metrics[] = $httpStr;
            }
            $lines[] = "   " . implode(' · ', $metrics) . " · {$lastCheckStr}";

            if ($status === 'down') {
                $cleanErr = $this->cleanReason($monitor->error_message ?? $monitor->last_error, 75);
                if ($cleanErr !== '') {
                    $lines[] = "   💬 <i>" . $this->e($cleanErr) . "</i>";
                }
            }
            $lines[] = "";

            if ($idx < 4) {
                $detailButtons[] = [
                    'text' => Str::limit($monitor->name, 20),
                    'callback_data' => "monitor:{$monitor->id}",
                ];
            }
        }

        if ($total > 12) {
            $lines[] = "<i>Menampilkan 12 dari {$total} monitor. Gunakan</i> <code>/monitor nama</code> <i>untuk detail.</i>";
        }

        $keyboardRows = [];
        for ($i = 0; $i < count($detailButtons); $i += 2) {
            $row = [$detailButtons[$i]];
            if (isset($detailButtons[$i + 1])) {
                $row[] = $detailButtons[$i + 1];
            }
            $keyboardRows[] = $row;
        }
        $keyboardRows[] = [
            ['text' => '🔄 Refresh', 'callback_data' => "groupm:{$firstMonitorId}"],
            ['text' => '📁 Semua Group', 'callback_data' => 'groups'],
        ];
        $keyboardRows[] = [
            ['text' => '📊 Status', 'callback_data' => 'status'],
            ['text' => '🚨 Insiden', 'callback_data' => 'incidents'],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), ['inline_keyboard' => $keyboardRows]);
    }

    private function sendMonitorDetail(string $chatId, string $search): void
    {
        $cleanSearch = trim(str_replace(['{', '}', '[', ']', '(', ')'], '', $search));

        if ($cleanSearch === '') {
            $this->sendMessage($chatId, "Masukkan nama atau ID monitor.\nContoh: <code>/monitor API Server</code>");
            return;
        }

        if (ctype_digit($cleanSearch)) {
            $monitor = Monitor::find((int) $cleanSearch);
        } else {
            $monitor = Monitor::whereRaw('LOWER(name) LIKE LOWER(?)', ["%{$cleanSearch}%"])->first();
        }

        if (!$monitor) {
            $similar = Monitor::whereRaw('LOWER(name) LIKE LOWER(?)', ["%{$cleanSearch}%"])
                ->orWhereRaw('LOWER(target) LIKE LOWER(?)', ["%{$cleanSearch}%"])
                ->limit(5)
                ->get(['name', 'group_name']);

            $lines = ["⚠️ Monitor tidak ditemukan: <code>" . $this->e($cleanSearch) . "</code>"];
            if ($similar->isNotEmpty()) {
                $lines[] = "";
                $lines[] = "<b>Monitor yang mirip:</b>";
                foreach ($similar as $m) {
                    $lines[] = "• " . $this->e($m->name) . " (" . $this->e($m->group_name ?: 'Uncategorized') . ")";
                }
            } else {
                $lines[] = "Gunakan <code>/search kata_kunci</code> untuk mencari monitor.";
            }

            $this->sendMessage($chatId, implode("\n", $lines));
            return;
        }

        $status = $monitor->last_status ?? 'unknown';
        $dot = !$monitor->enabled ? '⏸' : ($status === 'up' ? '🟢' : ($status === 'down' ? '🔴' : '⚪'));
        $stateText = $monitor->enabled ? 'Aktif' : 'Nonaktif / Pause';
        $targetDisplay = $monitor->port ? "{$monitor->target}:{$monitor->port}" : $monitor->target;

        $latestCheck = MonitorCheck::where('monitor_id', $monitor->id)
            ->orderBy('checked_at', 'desc')
            ->first(['status', 'latency_ms', 'http_status', 'error_message', 'checked_at']);

        $since24h = now()->subDay();
        $stats24h = MonitorCheck::where('monitor_id', $monitor->id)
            ->where('checked_at', '>=', $since24h)
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) as down_count, AVG(latency_ms) as avg_latency")
            ->first();
        $total24h = (int) ($stats24h->total ?? 0);
        $down24h = (int) ($stats24h->down_count ?? 0);
        $avgLatency = $stats24h->avg_latency !== null ? (float) $stats24h->avg_latency : null;
        $uptime24h = $this->calculateMonitorUptime($monitor);

        $recentIncidents = Incident::where('monitor_id', $monitor->id)
            ->orderBy('started_at', 'desc')
            ->limit(3)
            ->get(['id', 'status', 'started_at', 'ended_at']);

        $lines = [
            "{$dot} <b>" . $this->e($monitor->name) . "</b> (#{$monitor->id})",
            "",
            "<b>Konfigurasi</b>",
            "• Status: {$stateText} · Group: " . $this->e($monitor->group_name ?: 'Uncategorized'),
            "• Tipe: " . strtoupper((string) $monitor->type) . ($monitor->priority ? " · Prioritas P{$monitor->priority}" : ""),
            "• Target: <code>" . $this->e((string) $targetDisplay) . "</code>",
            "• Cek tiap {$monitor->interval_seconds}s · Timeout " . round(($monitor->timeout_ms ?? 5000) / 1000, 1) . "s",
            "",
            "<b>Status Terkini</b>",
            "• Live: <b>" . strtoupper($status) . "</b>" . ($monitor->consecutive_failures > 0 ? " ({$monitor->consecutive_failures}x gagal beruntun)" : ""),
        ];

        if ($monitor->last_checked_at) {
            $lastCheck = Carbon::parse($monitor->last_checked_at);
            $lines[] = "• Cek Terakhir: " . $lastCheck->format('d M Y, H:i:s') . " WIB (" . $lastCheck->diffForHumans() . ")";
        } else {
            $lines[] = "• Cek Terakhir: Belum pernah dicek";
        }

        $perfParts = [];
        if ($latestCheck?->http_status) {
            $perfParts[] = "HTTP {$latestCheck->http_status}";
        }
        if ($latestCheck?->latency_ms !== null) {
            $perfParts[] = "Latency {$latestCheck->latency_ms} ms";
        }
        if (!empty($perfParts)) {
            $lines[] = "• Respon: " . implode(' · ', $perfParts);
        }

        if ($monitor->ssl_cert_expiry) {
            $sslExp = Carbon::parse($monitor->ssl_cert_expiry);
            $lines[] = "• SSL Expired: " . $sslExp->format('d M Y') . " (" . $sslExp->diffForHumans() . ")";
        }

        $lines[] = "";
        $lines[] = "<b>Statistik 24 Jam</b>";
        $statParts = ["Uptime <b>" . number_format($uptime24h, 2) . "%</b>"];
        if ($total24h > 0) {
            $statParts[] = ($total24h - $down24h) . "/{$total24h} cek OK";
        }
        if ($avgLatency !== null) {
            $statParts[] = "Avg Latency " . round($avgLatency, 1) . " ms";
        }
        $lines[] = "• " . implode(' · ', $statParts);

        $lastErr = $this->cleanReason($monitor->error_message ?? $monitor->last_error ?? $latestCheck?->error_message, 220);
        if ($lastErr !== '') {
            $lines[] = "";
            $lines[] = "💬 <b>Error Terakhir:</b>";
            $lines[] = "<code>" . $this->e($lastErr) . "</code>";
        }

        if ($recentIncidents->isNotEmpty()) {
            $lines[] = "";
            $lines[] = "<b>Riwayat Insiden Terbaru</b>";
            foreach ($recentIncidents as $inc) {
                $incStart = Carbon::parse($inc->started_at);
                $incEnd = $inc->ended_at ? Carbon::parse($inc->ended_at) : now();
                $incDur = $this->formatDuration($this->diffSecondsAbs($incStart, $incEnd));
                $incStatus = strtoupper((string) ($inc->status ?: 'open'));
                $lines[] = "• #{$inc->id} [{$incStatus}] — " . $incStart->format('d/m H:i') . " ({$incDur})";
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => '🔄 Refresh', 'callback_data' => "monitor:{$monitor->id}"],
                    ['text' => '📁 Lihat Group', 'callback_data' => "groupm:{$monitor->id}"],
                ],
                [
                    ['text' => '🚨 Insiden Open', 'callback_data' => 'incidents:open'],
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function searchMonitors(string $chatId, string $keyword): void
    {
        $cleanKeyword = trim(str_replace(['{', '}', '[', ']', '(', ')'], '', $keyword));

        if ($cleanKeyword === '') {
            $this->sendMessage($chatId, "Masukkan kata kunci pencarian.\nContoh: <code>/search api</code>");
            return;
        }

        $monitors = Monitor::where(function ($query) use ($cleanKeyword) {
            $query->whereRaw('LOWER(name) LIKE LOWER(?)', ["%{$cleanKeyword}%"])
                  ->orWhereRaw('LOWER(target) LIKE LOWER(?)', ["%{$cleanKeyword}%"])
                  ->orWhereRaw('LOWER(group_name) LIKE LOWER(?)', ["%{$cleanKeyword}%"]);
        })->limit(10)->get();

        if ($monitors->isEmpty()) {
            $totalMonitors = Monitor::count();
            $lines = [
                "🔎 Tidak ditemukan monitor untuk <code>" . $this->e($cleanKeyword) . "</code>.",
                "Total monitor tersedia: {$totalMonitors}. Coba kata kunci lebih singkat atau gunakan <code>/groups</code>.",
            ];
            $this->sendMessage($chatId, implode("\n", $lines));
            return;
        }

        $lines = [
            "🔎 <b>Hasil Pencarian: \"" . $this->e($cleanKeyword) . "\"</b> ({$monitors->count()} ditemukan)",
            "",
        ];

        $buttons = [];
        foreach ($monitors as $index => $monitor) {
            $num = $index + 1;
            $status = $monitor->last_status ?? 'unknown';
            $dot = !$monitor->enabled ? '⏸' : ($status === 'up' ? '🟢' : ($status === 'down' ? '🔴' : '⚪'));
            $group = $this->e($monitor->group_name ?: 'Uncategorized');
            $uptime = $this->calculateMonitorUptime($monitor);

            $lines[] = "<b>{$num}.</b> {$dot} <b>" . $this->e($monitor->name) . "</b> (" . strtoupper($status) . ")";
            $lines[] = "   📁 {$group} · Uptime 24h: {$uptime}%";

            if ($index < 6) {
                $buttons[] = [
                    'text' => Str::limit($monitor->name, 22),
                    'callback_data' => "monitor:{$monitor->id}",
                ];
            }
        }

        $lines[] = "";
        $lines[] = "💡 Pilih tombol di bawah untuk lihat detail lengkap.";

        $keyboard = ['inline_keyboard' => []];
        for ($i = 0; $i < count($buttons); $i += 2) {
            $row = [$buttons[$i]];
            if (isset($buttons[$i + 1])) {
                $row[] = $buttons[$i + 1];
            }
            $keyboard['inline_keyboard'][] = $row;
        }

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function subscribe(string $chatId): void
    {
        $lines = [
            "🔔 <b>Aktifkan Notifikasi Telegram</b>",
            "1. Buka dashboard Uptime Monitor → menu <b>Notification Channels</b>.",
            "2. Tambah atau edit channel Telegram.",
            "3. Masukkan Chat ID: <code>" . $this->e($chatId) . "</code>",
            "4. Pilih channel ini pada monitor yang ingin dipantau.",
        ];

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function unsubscribe(string $chatId): void
    {
        $lines = [
            "🔕 <b>Nonaktifkan Notifikasi Telegram</b>",
            "Buka dashboard Uptime Monitor → menu <b>Notification Channels</b>, lalu nonaktifkan atau hapus channel dengan Chat ID <code>" . $this->e($chatId) . "</code>.",
        ];

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function sendPing(string $chatId): void
    {
        $dbStatus = 'OK';
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $dbStatus = 'ERROR (' . $e->getMessage() . ')';
        }

        $totalMonitors = Monitor::where('enabled', true)->count();
        $openIncidents = Incident::where('resolved', false)->count();

        $lines = [
            "🟢 <b>Pong — Bot Aktif</b>",
            "• Waktu Server: " . now()->format('d M Y, H:i:s') . " WIB",
            "• Database: <b>" . $this->e($dbStatus) . "</b>",
            "• Monitor Aktif: {$totalMonitors} · Insiden Aktif: {$openIncidents}",
        ];

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function sendUnknownCommand(string $chatId): void
    {
        $lines = [
            "Perintah tidak dikenali. Ketik <code>/help</code> untuk melihat daftar perintah.",
        ];

        $this->sendMessage($chatId, implode("\n", $lines), [
            'inline_keyboard' => [
                [
                    ['text' => '❓ Panduan', 'callback_data' => 'help'],
                    ['text' => '📊 Status', 'callback_data' => 'status'],
                ],
            ],
        ]);
    }

    /**
     * Always compute non-negative seconds difference regardless of Carbon 2/3 sign rules.
     */
    private function diffSecondsAbs(Carbon $from, Carbon $to): int
    {
        return (int) abs($from->diffInSeconds($to));
    }

    private function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($days > 0) {
            return $hours > 0 ? "{$days} hari {$hours} jam" : "{$days} hari";
        }
        if ($hours > 0) {
            return $minutes > 0 ? "{$hours} jam {$minutes} mnt" : "{$hours} jam";
        }
        if ($minutes > 0) {
            return "{$minutes} mnt";
        }
        return "{$secs} dtk";
    }

    /**
     * Strip noisy HTML bodies, duplicate emoji prefixes, and redundant resolution suffixes.
     */
    private function cleanReason(?string $raw, int $maxLength = 120): string
    {
        if ($raw === null || trim($raw) === '') {
            return '';
        }

        $text = trim($raw);
        // Remove "| Resolved after X seconds" suffix because duration is shown separately
        $text = preg_replace('/\s*\|\s*Resolved after \d+ seconds/i', '', $text);
        // Summarize HTML responses like "HTTP request returned status code 468: <!DOCTYPE html>..."
        if (preg_match('/^(.*?\bstatus code\s+\d{3}\b)[^<]*<(!DOCTYPE|html|head|body)/is', $text, $m)) {
            $text = trim($m[1]) . ' (HTML error response)';
        } else {
            $text = strip_tags($text);
        }
        // Strip leading decorative emoji/symbols from legacy description strings
        $text = preg_replace('/^[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\s:-]+/u', '', $text);
        $text = preg_replace('/\s+/', ' ', trim($text));

        return Str::limit($text, $maxLength);
    }

    private function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Send message to Telegram using HTML parse mode
     */
    private function sendMessage(string $chatId, string $text, ?array $keyboard = null): void
    {
        Log::info('Attempting to send Telegram message', ['chat_id' => $chatId, 'text_length' => strlen($text)]);

        $channel = NotificationChannel::where('type', 'telegram')
            ->where('is_enabled', true)
            ->first();

        if (!$channel) {
            Log::warning('No active Telegram channel found for command response');
            return;
        }

        $config = is_string($channel->config) ? json_decode($channel->config, true) : $channel->config;
        $botToken = $config['bot_token'] ?? '';

        if (empty($botToken)) {
            Log::error('Bot token not configured', ['config' => $config]);
            return;
        }

        try {
            $payload = [
                'chat_id' => $chatId,
                'text' => Str::limit($text, 4050, "\n\n... (pesan dipotong)"),
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ];

            if ($keyboard !== null) {
                $payload['reply_markup'] = json_encode($keyboard);
            }

            $response = Http::withOptions(['verify' => false])
                ->timeout(30)
                ->post("https://api.telegram.org/bot{$botToken}/sendMessage", $payload);

            if (!$response->successful()) {
                Log::error('Failed to send Telegram message', [
                    'chat_id' => $chatId,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
            } else {
                Log::info('Telegram message sent successfully', ['chat_id' => $chatId]);
            }
        } catch (\Exception $e) {
            Log::error('Telegram send message error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * Answer callback query to remove loading state
     */
    private function answerCallback(string $callbackId, ?string $text = null): void
    {
        $channel = NotificationChannel::where('type', 'telegram')
            ->where('is_enabled', true)
            ->first();

        if (!$channel) {
            return;
        }

        $config = is_string($channel->config) ? json_decode($channel->config, true) : $channel->config;
        $botToken = $config['bot_token'] ?? '';

        if (empty($botToken)) {
            return;
        }

        try {
            $payload = ['callback_query_id' => $callbackId];

            if ($text !== null) {
                $payload['text'] = $text;
            }

            Http::withOptions(['verify' => false])
                ->timeout(10)
                ->post("https://api.telegram.org/bot{$botToken}/answerCallbackQuery", $payload);
        } catch (\Exception $e) {
            Log::error('Answer callback error', ['error' => $e->getMessage()]);
        }
    }
}
