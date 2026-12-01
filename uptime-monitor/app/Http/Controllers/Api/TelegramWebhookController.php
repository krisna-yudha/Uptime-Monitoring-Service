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
                $this->sendMonitorGroups($chatId);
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
                $this->sendMessage($chatId, "Aksi tidak dikenali: <code>" . $this->e($action) . "</code>");
        }
    }

    /**
     * Handle Telegram commands
     */
    private function handleCommand(string $chatId, string $command): void
    {
        $parts = explode(' ', trim($command), 2);
        $rawCmd = strtolower($parts[0]);
        $cmd = explode('@', $rawCmd, 2)[0]; // Support /cmd@BotUsername in group chats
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
            "<b>UPTIME MONITOR BOT</b>",
            "───────────────",
            "Asisten monitoring layanan real-time. Gunakan perintah atau tombol di bawah untuk memeriksa status server, riwayat gangguan, dan statistik uptime.",
            "",
            "<b>Menu Utama</b>",
            "• <code>/status</code> — Ringkasan kesehatan per group",
            "• <code>/monitors</code> — Daftar ringkas seluruh monitor",
            "• <code>/groups</code> — Daftar group monitor",
            "• <code>/incidents</code> — Laporan &amp; filter insiden",
            "• <code>/uptime</code> — Statistik uptime 24 jam",
            "• <code>/help</code> — Panduan lengkap perintah",
            "",
            "<b>Informasi Koneksi</b>",
            "Chat ID: <code>" . $this->e($chatId) . "</code>",
            "<i>Masukkan Chat ID ini pada menu Notification Channels di dashboard untuk mengaktifkan alert otomatis.</i>",
        ];

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                    ['text' => 'Daftar Monitor', 'callback_data' => 'monitors'],
                ],
                [
                    ['text' => 'Groups', 'callback_data' => 'groups'],
                    ['text' => 'Incidents', 'callback_data' => 'incidents'],
                ],
                [
                    ['text' => 'Uptime 24h', 'callback_data' => 'uptime'],
                    ['text' => 'Panduan', 'callback_data' => 'help'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendHelp(string $chatId): void
    {
        $lines = [
            "<b>PANDUAN PERINTAH BOT</b>",
            "───────────────",
            "<b>Monitoring &amp; Status</b>",
            "• <code>/status</code> — Status kesehatan monitor per group",
            "• <code>/monitors</code> — Ringkasan total monitor aktif/nonaktif",
            "• <code>/groups</code> — Daftar seluruh group monitor",
            "• <code>/uptime</code> — Statistik uptime 24 jam terakhir",
            "• <code>/ping</code> — Cek respons bot &amp; koneksi database",
            "",
            "<b>Pencarian &amp; Detail</b>",
            "• <code>/search api</code> — Cari monitor (nama, target, group)",
            "• <code>/monitor API Server</code> — Detail lengkap 1 monitor",
            "• <code>/group Production</code> — Daftar monitor pada 1 group",
            "",
            "<b>Insiden</b>",
            "• <code>/incidents</code> — Menu filter insiden",
            "• <code>/incidents open</code> — Insiden yang masih down",
            "• <code>/incidents pending</code> — Insiden sedang ditangani",
            "• <code>/incidents resolved</code> — Insiden sudah selesai",
            "• <code>/incident 12</code> — Detail lengkap insiden #12",
            "",
            "<b>Pengaturan</b>",
            "• <code>/subscribe</code> — Cara aktifkan notifikasi ke chat ini",
            "• <code>/unsubscribe</code> — Cara nonaktifkan notifikasi",
            "",
            "<i>Catatan: Pencarian bersifat tidak peka huruf besar/kecil dan mendukung nama sebagian.</i>",
        ];

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                    ['text' => 'Incidents', 'callback_data' => 'incidents'],
                ],
                [
                    ['text' => 'Groups', 'callback_data' => 'groups'],
                    ['text' => 'Uptime 24h', 'callback_data' => 'uptime'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendStatus(string $chatId, int $page = 0): void
    {
        $allMonitors = Monitor::where('enabled', true)->get();

        if ($allMonitors->isEmpty()) {
            $this->sendMessage($chatId, "Belum ada monitor aktif yang terdaftar.");
            return;
        }

        $grouped = $allMonitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');

        // Prioritaskan group yang sedang bermasalah (punya monitor down)
        $sortedGroups = $grouped->sortByDesc(function ($groupMonitors) {
            return $groupMonitors->where('last_status', 'down')->count();
        });

        $totalMonitors = $allMonitors->count();
        $totalUp = $allMonitors->where('last_status', 'up')->count();
        $totalDown = $allMonitors->where('last_status', 'down')->count();
        $totalUnknown = $totalMonitors - $totalUp - $totalDown;
        $totalGroups = $grouped->count();
        $activeIncidents = Incident::where('resolved', false)->count();

        $perPage = 8;
        $totalPages = max(1, (int) ceil($totalGroups / $perPage));
        $currentPage = max(0, min($page, $totalPages - 1));
        $offset = $currentPage * $perPage;
        $pageGroups = $sortedGroups->slice($offset, $perPage, true);

        $overallHealth = $totalMonitors > 0 ? ($totalUp / $totalMonitors) * 100 : 0;
        $overallDot = $totalDown > 0 ? '🔴' : ($overallHealth >= 95 ? '🟢' : '🟡');

        $lines = [
            "<b>STATUS MONITORING SISTEM</b>",
            "<i>Diperbarui: " . now()->format('d M Y, H:i:s') . " WIB</i>",
            "───────────────",
            "{$overallDot} <b>Ringkasan Global</b>",
            "• Total Aktif: <b>{$totalMonitors}</b> monitor ({$totalGroups} group)",
            "• Status: <b>{$totalUp}</b> Up | <b>{$totalDown}</b> Down" . ($totalUnknown > 0 ? " | <b>{$totalUnknown}</b> Unknown" : ""),
            "• Kesehatan: <b>" . number_format($overallHealth, 1) . "%</b> | Insiden Aktif: <b>{$activeIncidents}</b>",
        ];

        if ($totalPages > 1) {
            $lines[] = "• Halaman: <b>" . ($currentPage + 1) . "/{$totalPages}</b>";
        }

        $lines[] = "";
        $lines[] = "<b>Detail per Group</b>";

        foreach ($pageGroups as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $downMonitors = $groupMonitors->where('last_status', 'down');
            $down = $downMonitors->count();
            $unknown = $total - $up - $down;
            $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;

            $dot = $down > 0 ? '🔴' : ($healthPercent >= 95 ? '🟢' : ($healthPercent >= 80 ? '🟡' : '🔴'));

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b> ({$up}/{$total} Up • " . number_format($healthPercent, 1) . "%)";

            $detailParts = [];
            if ($down > 0) {
                $detailParts[] = "Down: {$down}";
            }
            if ($unknown > 0) {
                $detailParts[] = "Unknown: {$unknown}";
            }
            if (!empty($detailParts)) {
                $lines[] = "   " . implode(' | ', $detailParts);
            }

            if ($down > 0) {
                $downNames = $downMonitors->take(3)->map(fn ($m) => $this->e($m->name))->implode(', ');
                $extra = $down > 3 ? " (+" . ($down - 3) . " lainnya)" : '';
                $lines[] = "   Bermasalah: <code>{$downNames}</code>{$extra}";
            }
        }

        $lines[] = "";
        $lines[] = "<i>Ketik</i> <code>/group nama_group</code> <i>untuk melihat daftar monitor per group.</i>";

        $keyboard = ['inline_keyboard' => []];
        if ($totalPages > 1) {
            $nav = [];
            if ($currentPage > 0) {
                $nav[] = ['text' => '« Sebelumnya', 'callback_data' => 'status:' . ($currentPage - 1)];
            }
            if ($currentPage < $totalPages - 1) {
                $nav[] = ['text' => 'Berikutnya »', 'callback_data' => 'status:' . ($currentPage + 1)];
            }
            if (!empty($nav)) {
                $keyboard['inline_keyboard'][] = $nav;
            }
        }

        $keyboard['inline_keyboard'][] = [
            ['text' => 'Refresh', 'callback_data' => 'status:' . $currentPage],
            ['text' => 'Groups', 'callback_data' => 'groups'],
        ];
        $keyboard['inline_keyboard'][] = [
            ['text' => 'Incidents Open', 'callback_data' => 'incidents:open'],
            ['text' => 'Uptime 24h', 'callback_data' => 'uptime'],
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
                "<b>LAPORAN INSIDEN</b>",
                "───────────────",
                "<b>Ringkasan Saat Ini</b>",
                "• 🔴 Open (Down): <b>{$openCount}</b>",
                "• 🟡 Ditangani (Pending): <b>{$pendingCount}</b>",
                "• 🟢 Selesai (Resolved): <b>{$resolvedCount}</b>",
                "• Hari Ini: <b>{$todayCount}</b>",
                "",
                "<b>Filter Perintah</b>",
                "• <code>/incidents open</code> — Sedang down",
                "• <code>/incidents pending</code> — Sedang ditangani",
                "• <code>/incidents resolved</code> — Sudah selesai",
                "• <code>/incidents today</code> — Kejadian hari ini",
                "• <code>/incidents week</code> — 7 hari terakhir",
                "• <code>/incidents all</code> — 10 insiden terbaru",
                "• <code>/incident &lt;id&gt;</code> — Detail 1 insiden",
            ];

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => "Open ({$openCount})", 'callback_data' => 'incidents:open'],
                        ['text' => "Ditangani ({$pendingCount})", 'callback_data' => 'incidents:pending'],
                    ],
                    [
                        ['text' => 'Resolved', 'callback_data' => 'incidents:resolved'],
                        ['text' => 'Hari Ini', 'callback_data' => 'incidents:today'],
                    ],
                    [
                        ['text' => 'Minggu Ini', 'callback_data' => 'incidents:week'],
                        ['text' => 'Semua', 'callback_data' => 'incidents:all'],
                    ],
                    [
                        ['text' => 'Kembali ke Status', 'callback_data' => 'status'],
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
                $filterText = 'Ditangani (Pending)';
                break;
            case 'resolved':
                $query->where('status', 'resolved');
                $filterText = 'Selesai (Resolved)';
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
                $filterText = 'Semua';
                break;
        }

        $total = (clone $query)->count();
        $incidents = $query->limit(8)->get();

        if ($incidents->isEmpty()) {
            $msg = $filterText !== 'Semua'
                ? "Tidak ada insiden untuk filter <b>" . $this->e($filterText) . "</b>."
                : "Tidak ada insiden tercatat.";
            $this->sendMessage($chatId, $msg, [
                'inline_keyboard' => [
                    [
                        ['text' => 'Semua Insiden', 'callback_data' => 'incidents:all'],
                        ['text' => 'Menu Filter', 'callback_data' => 'incidents'],
                    ],
                ],
            ]);
            return;
        }

        $lines = [
            "<b>DAFTAR INSIDEN</b> — " . $this->e($filterText),
            "<i>Menampilkan {$incidents->count()} dari {$total} insiden</i>",
            "───────────────",
        ];

        foreach ($incidents as $index => $incident) {
            $num = $index + 1;
            $status = $incident->status ?: 'open';
            $statusTag = match ($status) {
                'open' => '🔴 DOWN',
                'pending', 'investigating' => '🟡 DITANGANI',
                'resolved' => '🟢 SELESAI',
                default => '⚪ ' . strtoupper($status),
            };

            $monitorName = $this->e($incident->monitor?->name ?? "Monitor #{$incident->monitor_id}");
            $group = $this->e($incident->monitor?->group_name ?: 'Uncategorized');
            $type = strtoupper((string) ($incident->monitor?->type ?? 'http'));
            $target = $this->e(Str::limit((string) ($incident->monitor?->target ?? '-'), 45));

            $startedAt = Carbon::parse($incident->started_at);
            $endedRaw = $incident->ended_at ?? $incident->resolved_at ?? null;

            if ($endedRaw) {
                $endedAt = Carbon::parse($endedRaw);
                $durationText = $this->formatDuration($endedAt->diffInSeconds($startedAt));
                $timeLine = $startedAt->format('d/m H:i') . " → " . $endedAt->format('d/m H:i') . " ({$durationText})";
            } else {
                $durationText = $this->formatDuration(now()->diffInSeconds($startedAt));
                $timeLine = $startedAt->format('d/m H:i') . " (berlangsung {$durationText})";
            }

            $lines[] = "<b>{$num}. {$monitorName}</b> [<code>#{$incident->id}</code>] • {$statusTag}";
            $lines[] = "   Group: {$group} | Tipe: {$type}";
            $lines[] = "   Target: <code>{$target}</code>";
            $lines[] = "   Waktu: {$timeLine}";

            if ($incident->acknowledged_by) {
                $lines[] = "   PIC: " . $this->e($incident->acknowledged_by);
            }

            $reason = $incident->description ?: $incident->monitor?->error_message ?: $incident->monitor?->last_error;
            if ($reason) {
                $lines[] = "   Penyebab: <i>" . $this->e(Str::limit(trim($reason), 90)) . "</i>";
            }
            $lines[] = "";
        }

        $lines[] = "<i>Ketik</i> <code>/incident &lt;id&gt;</code> <i>untuk melihat detail &amp; log aktivitas.</i>";

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Open', 'callback_data' => 'incidents:open'],
                    ['text' => 'Ditangani', 'callback_data' => 'incidents:pending'],
                    ['text' => 'Resolved', 'callback_data' => 'incidents:resolved'],
                ],
                [
                    ['text' => 'Hari Ini', 'callback_data' => 'incidents:today'],
                    ['text' => 'Refresh', 'callback_data' => 'incidents:' . $cleanFilter],
                    ['text' => 'Menu Filter', 'callback_data' => 'incidents'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendIncidentDetail(string $chatId, string $idInput): void
    {
        $cleanId = trim(ltrim($idInput, '#'));
        if ($cleanId === '' || !ctype_digit($cleanId)) {
            $this->sendMessage($chatId, "Masukkan ID insiden yang valid.\nContoh: <code>/incident 12</code>");
            return;
        }

        $incident = Incident::with('monitor')->find((int) $cleanId);
        if (!$incident) {
            $this->sendMessage($chatId, "Insiden <code>#{$this->e($cleanId)}</code> tidak ditemukan.");
            return;
        }

        $status = $incident->status ?: 'open';
        $statusLabel = match ($status) {
            'open' => '🔴 DOWN / OPEN',
            'pending', 'investigating' => '🟡 DITANGANI',
            'resolved' => '🟢 SELESAI',
            default => strtoupper($status),
        };

        $startedAt = Carbon::parse($incident->started_at);
        $endedRaw = $incident->ended_at ?? null;
        $endedAt = $endedRaw ? Carbon::parse($endedRaw) : null;
        $durationText = $this->formatDuration(($endedAt ?? now())->diffInSeconds($startedAt));

        $monitorName = $this->e($incident->monitor?->name ?? "Monitor #{$incident->monitor_id}");
        $group = $this->e($incident->monitor?->group_name ?: 'Uncategorized');
        $type = strtoupper((string) ($incident->monitor?->type ?? 'http'));
        $target = $this->e((string) ($incident->monitor?->target ?? '-'));

        $lines = [
            "<b>DETAIL INSIDEN #{$incident->id}</b>",
            "───────────────",
            "<b>Monitor:</b> {$monitorName}",
            "<b>Group:</b> {$group} | <b>Tipe:</b> {$type}",
            "<b>Target:</b> <code>{$target}</code>",
            "",
            "<b>Status Penanganan</b>",
            "• Status: <b>{$statusLabel}</b>",
            "• Alert Status: " . $this->e($incident->alert_status ?: 'none'),
            "• Mulai: " . $startedAt->format('d M Y, H:i:s') . " WIB",
            "• Selesai: " . ($endedAt ? $endedAt->format('d M Y, H:i:s') . " WIB" : "Masih berlangsung"),
            "• Total Durasi: <b>{$durationText}</b>",
        ];

        if ($incident->acknowledged_by || $incident->acknowledged_at) {
            $ackAt = $incident->acknowledged_at ? Carbon::parse($incident->acknowledged_at)->format('d M H:i') : '-';
            $lines[] = "• PIC: <b>" . $this->e($incident->acknowledged_by ?: '-') . "</b> ({$ackAt})";
        }

        if ($incident->description) {
            $lines[] = "";
            $lines[] = "<b>Deskripsi</b>";
            $lines[] = "<i>" . $this->e(Str::limit(trim($incident->description), 260)) . "</i>";
        }

        $lastErr = $incident->monitor?->error_message ?? $incident->monitor?->last_error;
        if ($lastErr) {
            $lines[] = "";
            $lines[] = "<b>Error Terakhir Monitor</b>";
            $lines[] = "<pre>" . $this->e(Str::limit(trim($lastErr), 260)) . "</pre>";
        }

        $logs = is_array($incident->alert_log) ? $incident->alert_log : [];
        if (!empty($logs)) {
            $lines[] = "";
            $lines[] = "<b>Aktivitas Terbaru (" . count($logs) . " total)</b>";
            foreach (array_slice(array_reverse($logs), 0, 3) as $entry) {
                $ts = isset($entry['timestamp']) ? Carbon::parse($entry['timestamp'])->format('d/m H:i') : '-';
                $msg = $this->e(Str::limit((string) ($entry['message'] ?? '-'), 90));
                $meta = $entry['metadata'] ?? [];
                $note = $meta['note'] ?? $meta['resolution_note'] ?? $meta['note_content'] ?? null;
                $lines[] = "• [{$ts}] {$msg}";
                if ($note && $note !== 'No additional notes' && $note !== 'No resolution notes') {
                    $lines[] = "  Catatan: <i>" . $this->e(Str::limit((string) $note, 90)) . "</i>";
                }
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Refresh', 'callback_data' => "incident:{$incident->id}"],
                    ['text' => 'Detail Monitor', 'callback_data' => "monitor:{$incident->monitor_id}"],
                ],
                [
                    ['text' => 'Daftar Insiden', 'callback_data' => 'incidents:open'],
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendMonitors(string $chatId): void
    {
        $monitors = Monitor::all();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "Belum ada monitor yang terdaftar.");
            return;
        }

        $grouped = $monitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');

        $totalMonitors = $monitors->count();
        $totalEnabled = $monitors->where('enabled', true)->count();
        $totalPaused = $totalMonitors - $totalEnabled;
        $totalUp = $monitors->where('last_status', 'up')->count();
        $totalDown = $monitors->where('last_status', 'down')->count();

        $lines = [
            "<b>RINGKASAN MONITOR</b>",
            "───────────────",
            "• Total: <b>{$totalMonitors}</b> monitor ({$totalEnabled} aktif, {$totalPaused} nonaktif)",
            "• Status: <b>{$totalUp}</b> Up | <b>{$totalDown}</b> Down",
            "• Total Group: <b>{$grouped->count()}</b>",
            "",
            "<b>Daftar per Group</b>",
        ];

        foreach ($grouped as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $enabled = $groupMonitors->where('enabled', true)->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $down = $groupMonitors->where('last_status', 'down')->count();
            $dot = $down > 0 ? '🔴' : ($up === $total ? '🟢' : '🟡');

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b> — {$total} monitor ({$enabled} aktif | {$up} Up, {$down} Down)";
        }

        $lines[] = "";
        $lines[] = "<i>Ketik</i> <code>/group nama_group</code> <i>atau</i> <code>/monitor nama_monitor</code> <i>untuk detail.</i>";

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Groups', 'callback_data' => 'groups'],
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                ],
                [
                    ['text' => 'Refresh', 'callback_data' => 'monitors'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendUptime(string $chatId): void
    {
        $monitors = Monitor::where('enabled', true)->get();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "Tidak ada monitor aktif.");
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
                $poor[] = ['id' => $monitor->id, 'name' => $monitor->name, 'uptime' => $uptime];
            } elseif ($uptime < 95) {
                $warning[] = ['id' => $monitor->id, 'name' => $monitor->name, 'uptime' => $uptime];
            } elseif ($uptime < 99) {
                $goodCount++;
            } else {
                $excellentCount++;
            }

            $totalUptime += $uptime;
            $count++;
        }

        $avgUptime = $count > 0 ? $totalUptime / $count : 0;
        $avgDot = $avgUptime >= 99 ? '🟢' : ($avgUptime >= 95 ? '🟢' : ($avgUptime >= 90 ? '🟡' : '🔴'));

        $lines = [
            "<b>STATISTIK UPTIME (24 JAM)</b>",
            "───────────────",
            "{$avgDot} Rata-rata Uptime: <b>" . number_format($avgUptime, 2) . "%</b> ({$count} monitor aktif)",
            "• Prima (≥ 99%): <b>{$excellentCount}</b> monitor",
            "• Baik (95–98.9%): <b>{$goodCount}</b> monitor",
            "• Peringatan (90–94.9%): <b>" . count($warning) . "</b> monitor",
            "• Kritis (&lt; 90%): <b>" . count($poor) . "</b> monitor",
        ];

        if (!empty($poor)) {
            $lines[] = "";
            $lines[] = "<b>🔴 Perlu Perhatian (&lt; 90%)</b>";
            foreach (array_slice($poor, 0, 8) as $m) {
                $lines[] = "• " . $this->e($m['name']) . ": <b>" . number_format($m['uptime'], 2) . "%</b>";
            }
        }

        if (!empty($warning)) {
            $lines[] = "";
            $lines[] = "<b>🟡 Peringatan (90–94.9%)</b>";
            foreach (array_slice($warning, 0, 8) as $m) {
                $lines[] = "• " . $this->e($m['name']) . ": <b>" . number_format($m['uptime'], 2) . "%</b>";
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Refresh', 'callback_data' => 'uptime'],
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                ],
                [
                    ['text' => 'Groups', 'callback_data' => 'groups'],
                    ['text' => 'Incidents', 'callback_data' => 'incidents'],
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
                $totalDowntimeSeconds += $endedAt->diffInSeconds($startedAt);
            }
        }

        $uptimeSeconds = max(0, 86400 - $totalDowntimeSeconds);
        return round(($uptimeSeconds / 86400) * 100, 2);
    }

    private function sendMonitorGroups(string $chatId): void
    {
        $monitors = Monitor::all();

        if ($monitors->isEmpty()) {
            $this->sendMessage($chatId, "Belum ada monitor yang terdaftar.");
            return;
        }

        $grouped = $monitors->groupBy(fn ($m) => $m->group_name ?: 'Uncategorized');

        $lines = [
            "<b>DAFTAR GROUP MONITOR</b>",
            "<i>Total {$grouped->count()} group</i>",
            "───────────────",
        ];

        $buttons = [];
        $count = 0;

        foreach ($grouped as $groupName => $groupMonitors) {
            $total = $groupMonitors->count();
            $active = $groupMonitors->where('enabled', true)->count();
            $up = $groupMonitors->where('last_status', 'up')->count();
            $down = $groupMonitors->where('last_status', 'down')->count();
            $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;
            $dot = $down > 0 ? '🔴' : ($healthPercent >= 95 ? '🟢' : '🟡');

            $lines[] = "{$dot} <b>" . $this->e((string) $groupName) . "</b>";
            $lines[] = "   Monitor: {$total} ({$active} aktif) | Up: {$up} | Down: {$down} | Health: " . number_format($healthPercent, 1) . "%";

            if ($count < 10) {
                $buttons[] = [
                    'text' => Str::limit((string) $groupName, 22) . " ({$up}/{$total})",
                    'callback_data' => "group:{$groupName}",
                ];
                $count++;
            }
        }

        $lines[] = "";
        $lines[] = "<i>Pilih tombol di bawah atau ketik</i> <code>/group nama_group</code>.";

        $keyboard = ['inline_keyboard' => []];
        for ($i = 0; $i < count($buttons); $i += 2) {
            $row = [$buttons[$i]];
            if (isset($buttons[$i + 1])) {
                $row[] = $buttons[$i + 1];
            }
            $keyboard['inline_keyboard'][] = $row;
        }
        $keyboard['inline_keyboard'][] = [
            ['text' => 'Refresh', 'callback_data' => 'groups'],
            ['text' => 'Status Sistem', 'callback_data' => 'status'],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
    }

    private function sendGroupMonitors(string $chatId, string $groupName): void
    {
        $cleanName = trim(str_replace(['{', '}', '[', ']', '(', ')'], '', $groupName));

        if ($cleanName === '') {
            $this->sendMessage($chatId, "Masukkan nama group.\nContoh: <code>/group Production</code>");
            return;
        }

        if (strtolower($cleanName) === 'uncategorized') {
            $monitors = Monitor::whereNull('group_name')->orWhere('group_name', '')->get();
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

            $lines = ["Group tidak ditemukan: <code>" . $this->e($cleanName) . "</code>"];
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
        $up = $monitors->where('last_status', 'up')->count();
        $down = $monitors->where('last_status', 'down')->count();
        $total = $monitors->count();
        $unknown = $total - $up - $down;
        $healthPercent = $total > 0 ? ($up / $total) * 100 : 0;

        $lines = [
            "<b>GROUP: " . $this->e($actualGroup) . "</b>",
            "Total: {$total} monitor | Up: {$up} | Down: {$down}" . ($unknown > 0 ? " | Unknown: {$unknown}" : "") . " | Health: " . number_format($healthPercent, 1) . "%",
            "───────────────",
        ];

        $monitorIds = $monitors->pluck('id')->all();
        $latestChecks = MonitorCheck::whereIn('monitor_id', $monitorIds)
            ->orderBy('checked_at', 'desc')
            ->get()
            ->unique('monitor_id')
            ->keyBy('monitor_id');

        foreach ($monitors->take(15) as $monitor) {
            $status = $monitor->last_status ?? 'unknown';
            $dot = !$monitor->enabled ? '⏸' : ($status === 'up' ? '🟢' : ($status === 'down' ? '🔴' : '⚪'));
            $type = strtoupper((string) $monitor->type);
            $check = $latestChecks->get($monitor->id);
            $uptime = $this->calculateMonitorUptime($monitor);

            $latencyStr = $check?->latency_ms !== null ? "{$check->latency_ms} ms" : '-';
            $httpStr = $check?->http_status ? "HTTP {$check->http_status}" : null;
            $lastCheckStr = $monitor->last_checked_at
                ? Carbon::parse($monitor->last_checked_at)->diffForHumans()
                : 'Belum dicek';

            $lines[] = "{$dot} <b>" . $this->e($monitor->name) . "</b> (" . ($monitor->enabled ? strtoupper($status) : 'PAUSED') . ")";
            $lines[] = "   {$type}: <code>" . $this->e(Str::limit((string) $monitor->target, 45)) . "</code>";
            $metrics = ["Uptime 24h: {$uptime}%", "Latency: {$latencyStr}"];
            if ($httpStr) {
                $metrics[] = $httpStr;
            }
            $lines[] = "   " . implode(' | ', $metrics);
            $lines[] = "   Interval: {$monitor->interval_seconds}s | Cek terakhir: {$lastCheckStr}";

            if ($status === 'down' && ($monitor->error_message || $monitor->last_error)) {
                $err = Str::limit((string) ($monitor->error_message ?? $monitor->last_error), 80);
                $lines[] = "   Error: <i>" . $this->e($err) . "</i>";
            }
            $lines[] = "";
        }

        if ($total > 15) {
            $lines[] = "<i>Menampilkan 15 dari {$total} monitor. Gunakan</i> <code>/monitor nama</code> <i>untuk detail spesifik.</i>";
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Refresh', 'callback_data' => "group:{$actualGroup}"],
                    ['text' => 'Semua Group', 'callback_data' => 'groups'],
                ],
                [
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                    ['text' => 'Incidents', 'callback_data' => 'incidents'],
                ],
            ],
        ];

        $this->sendMessage($chatId, implode("\n", $lines), $keyboard);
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
                ->get(['id', 'name', 'group_name']);

            $lines = ["Monitor tidak ditemukan: <code>" . $this->e($cleanSearch) . "</code>"];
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
        $checks24h = MonitorCheck::where('monitor_id', $monitor->id)
            ->where('checked_at', '>=', $since24h)
            ->get(['status', 'latency_ms']);
        $total24h = $checks24h->count();
        $down24h = $checks24h->where('status', 'down')->count();
        $avgLatency = $checks24h->pluck('latency_ms')->filter(fn ($v) => $v !== null)->avg();
        $uptime24h = $this->calculateMonitorUptime($monitor);

        $recentIncidents = Incident::where('monitor_id', $monitor->id)
            ->orderBy('started_at', 'desc')
            ->limit(3)
            ->get(['id', 'status', 'started_at', 'ended_at']);

        $lines = [
            "{$dot} <b>DETAIL MONITOR: " . $this->e($monitor->name) . "</b>",
            "───────────────",
            "<b>Informasi Konfigurasi</b>",
            "• ID: <code>#{$monitor->id}</code> | Status Monitoring: <b>{$stateText}</b>",
            "• Group: " . $this->e($monitor->group_name ?: 'Uncategorized'),
            "• Tipe: " . strtoupper((string) $monitor->type) . ($monitor->priority ? " | Prioritas: P{$monitor->priority}" : ""),
            "• Target: <code>" . $this->e((string) $targetDisplay) . "</code>",
            "• Interval Cek: {$monitor->interval_seconds}s | Timeout: " . round(($monitor->timeout_ms ?? 5000) / 1000, 1) . "s | Retries: " . ($monitor->retries ?? 0),
            "",
            "<b>Status &amp; Performa Terkini</b>",
            "• Status Live: <b>" . strtoupper($status) . "</b>" . ($monitor->consecutive_failures > 0 ? " ({$monitor->consecutive_failures}x gagal beruntun)" : ""),
        ];

        if ($monitor->last_checked_at) {
            $lastCheck = Carbon::parse($monitor->last_checked_at);
            $lines[] = "• Cek Terakhir: " . $lastCheck->format('d M Y, H:i:s') . " WIB (" . $lastCheck->diffForHumans() . ")";
        } else {
            $lines[] = "• Cek Terakhir: Belum pernah dicek";
        }

        if ($latestCheck?->http_status) {
            $lines[] = "• HTTP Status Terakhir: <code>{$latestCheck->http_status}</code>";
        }
        if ($latestCheck?->latency_ms !== null) {
            $lines[] = "• Latency Terakhir: <b>{$latestCheck->latency_ms} ms</b>";
        }
        if ($monitor->ssl_cert_expiry) {
            $sslExp = Carbon::parse($monitor->ssl_cert_expiry);
            $lines[] = "• Masa Berlaku SSL: " . $sslExp->format('d M Y') . " (" . $sslExp->diffForHumans() . ")";
        }

        $lines[] = "";
        $lines[] = "<b>Statistik 24 Jam Terakhir</b>";
        $lines[] = "• Uptime: <b>" . number_format($uptime24h, 2) . "%</b>";
        if ($total24h > 0) {
            $up24h = $total24h - $down24h;
            $lines[] = "• Total Pengecekan: {$total24h} ({$up24h} OK, {$down24h} gagal)";
        }
        if ($avgLatency !== null) {
            $lines[] = "• Rata-rata Latency: " . round($avgLatency, 1) . " ms";
        }

        $lastErr = $monitor->error_message ?? $monitor->last_error ?? $latestCheck?->error_message;
        if ($lastErr) {
            $lines[] = "";
            $lines[] = "<b>Error Terakhir</b>";
            $lines[] = "<pre>" . $this->e(Str::limit(trim($lastErr), 260)) . "</pre>";
        }

        if ($recentIncidents->isNotEmpty()) {
            $lines[] = "";
            $lines[] = "<b>Riwayat Insiden Terbaru</b>";
            foreach ($recentIncidents as $inc) {
                $incStart = Carbon::parse($inc->started_at)->format('d/m H:i');
                $incDur = $this->formatDuration(($inc->ended_at ? Carbon::parse($inc->ended_at) : now())->diffInSeconds(Carbon::parse($inc->started_at)));
                $incStatus = strtoupper((string) ($inc->status ?: 'open'));
                $lines[] = "• <code>#{$inc->id}</code> [{$incStatus}] — {$incStart} ({$incDur})";
            }
        }

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => 'Refresh', 'callback_data' => "monitor:{$monitor->id}"],
                    ['text' => 'Lihat Group', 'callback_data' => 'group:' . ($monitor->group_name ?: 'Uncategorized')],
                ],
                [
                    ['text' => 'Incidents Open', 'callback_data' => 'incidents:open'],
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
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
        })->limit(12)->get();

        if ($monitors->isEmpty()) {
            $totalMonitors = Monitor::count();
            $lines = [
                "Tidak ditemukan monitor untuk kata kunci: <code>" . $this->e($cleanKeyword) . "</code>",
                "Total monitor tersedia: {$totalMonitors}",
                "",
                "Tips: coba kata kunci lebih singkat, atau gunakan <code>/monitors</code> / <code>/groups</code>.",
            ];
            $this->sendMessage($chatId, implode("\n", $lines));
            return;
        }

        $lines = [
            "<b>HASIL PENCARIAN: \"" . $this->e($cleanKeyword) . "\"</b>",
            "<i>Ditemukan {$monitors->count()} monitor</i>",
            "───────────────",
        ];

        $buttons = [];
        foreach ($monitors as $index => $monitor) {
            $num = $index + 1;
            $status = $monitor->last_status ?? 'unknown';
            $dot = !$monitor->enabled ? '⏸' : ($status === 'up' ? '🟢' : ($status === 'down' ? '🔴' : '⚪'));
            $group = $this->e($monitor->group_name ?: 'Uncategorized');
            $uptime = $this->calculateMonitorUptime($monitor);

            $lines[] = "<b>{$num}.</b> {$dot} <b>" . $this->e($monitor->name) . "</b> (" . strtoupper($status) . ")";
            $lines[] = "   Group: {$group} | Uptime 24h: {$uptime}%";
            $lines[] = "   Target: <code>" . $this->e(Str::limit((string) $monitor->target, 45)) . "</code>";
            $lines[] = "";

            if ($index < 6) {
                $buttons[] = [
                    'text' => Str::limit($monitor->name, 24),
                    'callback_data' => "monitor:{$monitor->id}",
                ];
            }
        }

        $lines[] = "<i>Ketik</i> <code>/monitor nama_monitor</code> <i>atau pilih tombol di bawah untuk detail.</i>";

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
            "<b>AKTIFKAN NOTIFIKASI TELEGRAM</b>",
            "───────────────",
            "1. Buka dashboard web Uptime Monitor.",
            "2. Masuk ke menu <b>Notification Channels</b>.",
            "3. Tambah atau edit channel Telegram.",
            "4. Masukkan Chat ID berikut: <code>" . $this->e($chatId) . "</code>",
            "5. Pastikan channel tersebut dipilih pada monitor yang ingin dipantau.",
        ];

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function unsubscribe(string $chatId): void
    {
        $lines = [
            "<b>NONAKTIFKAN NOTIFIKASI TELEGRAM</b>",
            "───────────────",
            "1. Buka dashboard web Uptime Monitor.",
            "2. Masuk ke menu <b>Notification Channels</b>.",
            "3. Nonaktifkan (disable) atau hapus channel dengan Chat ID: <code>" . $this->e($chatId) . "</code>",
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
            "<b>PONG — BOT AKTIF</b>",
            "───────────────",
            "• Waktu Server: " . now()->format('d M Y, H:i:s') . " WIB",
            "• Status Database: <b>" . $this->e($dbStatus) . "</b>",
            "• Monitor Aktif: {$totalMonitors} | Insiden Aktif: {$openIncidents}",
        ];

        $this->sendMessage($chatId, implode("\n", $lines));
    }

    private function sendUnknownCommand(string $chatId): void
    {
        $lines = [
            "Perintah tidak dikenali.",
            "Ketik <code>/help</code> untuk melihat daftar perintah yang tersedia.",
        ];

        $this->sendMessage($chatId, implode("\n", $lines), [
            'inline_keyboard' => [
                [
                    ['text' => 'Panduan (/help)', 'callback_data' => 'help'],
                    ['text' => 'Status Sistem', 'callback_data' => 'status'],
                ],
            ],
        ]);
    }

    private function formatDuration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($days > 0) {
            return "{$days}h {$hours}j {$minutes}m";
        }
        if ($hours > 0) {
            return "{$hours}j {$minutes}m {$secs}d";
        }
        if ($minutes > 0) {
            return "{$minutes}m {$secs}d";
        }
        return "{$secs}d";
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
