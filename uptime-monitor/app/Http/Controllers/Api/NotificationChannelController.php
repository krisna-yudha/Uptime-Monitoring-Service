<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationChannel;
use App\Models\Monitor;
use App\Jobs\SendNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class NotificationChannelController extends Controller
{
    /**
     * Display a listing of the resource.
     * All users can see all notification channels (admin and regular users)
     */
    public function index(): JsonResponse
    {
        // Show all notification channels to all authenticated users
        // This allows any user to use any configured bot for their monitors
        $channels = NotificationChannel::with('creator:id,name,email')
            ->latest()
            ->get();

        // Add creator info to each channel
        $channels->transform(function ($channel) {
            $channel->created_by_name = $channel->creator->name ?? 'Unknown';
            $channel->created_by_email = $channel->creator->email ?? '';
            unset($channel->creator);
            return $channel;
        });

        return response()->json([
            'success' => true,
            'data' => $channels
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'type' => 'required|in:telegram,discord,slack,webhook',
            'config' => 'required|array',
            'config.webhook_url' => 'required_if:type,discord,slack,webhook|url',
            'config.bot_token' => 'required_if:type,telegram|string',
            'config.chat_id' => 'required_if:type,telegram|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        $channel = NotificationChannel::create([
            'name' => $request->name,
            'type' => $request->type,
            'config' => $request->config,
            'created_by' => auth('api')->id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Notification channel created successfully',
            'data' => $channel
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show(NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->created_by !== auth('api')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $notificationChannel
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->created_by !== auth('api')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'type' => 'sometimes|in:telegram,discord,slack,webhook',
            'config' => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        $notificationChannel->update($validator->validated());

        return response()->json([
            'success' => true,
            'message' => 'Notification channel updated successfully',
            'data' => $notificationChannel
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->created_by !== auth('api')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        $notificationChannel->delete();

        return response()->json([
            'success' => true,
            'message' => 'Notification channel deleted successfully'
        ]);
    }

    /**
     * Toggle notification channel enabled/disabled status
     */
    public function toggle(NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->created_by !== auth('api')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        $notificationChannel->update([
            'is_enabled' => !$notificationChannel->is_enabled
        ]);

        return response()->json([
            'success' => true,
            'message' => $notificationChannel->is_enabled 
                ? 'Notification channel enabled successfully' 
                : 'Notification channel disabled successfully',
            'data' => $notificationChannel
        ]);
    }

    /**
     * Test notification channel (FR-15)
     */
    public function test(Request $request, NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->created_by !== auth('api')->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized access'
            ], 403);
        }

        try {
            // Send test notification directly without using queue
            $this->sendTestNotification($notificationChannel);

            return response()->json([
                'success' => true,
                'message' => 'Test notification sent successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Test notification failed', [
                'channel_id' => $notificationChannel->id,
                'channel_type' => $notificationChannel->type,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to send test notification: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Send test notification directly to a channel
     */
    private function sendTestNotification(NotificationChannel $channel): void
    {
        $nowFormatted = now()->format('d M Y, H:i:s') . ' WIB';
        $appName = config('app.name', 'Uptime Monitor');
        $env = strtoupper((string) config('app.env', 'production'));

        $message = [
            'title' => '🧪 Test Notification',
            'message' => "This is a test notification from **{$appName}**\n\n" .
                       "📣 **Channel:** {$channel->name}\n" .
                       "🌐 **Environment:** {$env}\n" .
                       "⏰ **Test Time:** {$nowFormatted}\n" .
                       "✅ If you receive this, notifications are working correctly!",
            'color' => '#3742fa',
            'timestamp' => now()->toISOString(),
        ];

        switch ($channel->type) {
            case 'telegram':
                $this->sendTelegramTest($channel, $message);
                break;
            case 'discord':
                $this->sendDiscordTest($channel, $message);
                break;
            case 'slack':
                $this->sendSlackTest($channel, $message);
                break;
            case 'webhook':
                $this->sendWebhookTest($channel, $message);
                break;
            default:
                throw new \Exception("Unsupported notification channel type: {$channel->type}");
        }
    }

    private function sendTelegramTest(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $botToken = $config['bot_token'] ?? '';
        $chatId = $config['chat_id'] ?? '';

        if (empty($botToken) || empty($chatId)) {
            throw new \Exception("Telegram bot token or chat ID not configured");
        }

        $e = fn (?string $val) => htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $appName = $e(config('app.name', 'Uptime Monitor'));
        $env = $e(strtoupper((string) config('app.env', 'production')));
        $nowFormatted = now()->format('d M Y, H:i:s') . ' WIB';

        $telegramHtml = "<b>TEST NOTIFIKASI TELEGRAM</b>\n" .
            "───────────────\n" .
            "<b>Channel:</b> {$e($channel->name)} (<code>#{$channel->id}</code>)\n" .
            "<b>Chat ID:</b> <code>{$e((string) $chatId)}</code>\n" .
            "<b>Sistem:</b> {$appName} ({$env})\n" .
            "<b>Waktu Test:</b> {$nowFormatted}\n\n" .
            "<b>Jenis Alert Aktif</b>\n" .
            "• Monitor Down (HTTP status, latency &amp; pesan error)\n" .
            "• Critical Outage (eskalasi kegagalan beruntun)\n" .
            "• Monitor Recovered (durasi downtime &amp; uptime 24 jam)\n\n" .
            "Koneksi bot Telegram berhasil dan siap menerima alert real-time.";

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)
            ->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $telegramHtml,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

        if (!$response->successful()) {
            throw new \Exception("Telegram API error: " . $response->body());
        }
    }

    private function sendDiscordTest(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';

        if (empty($webhookUrl)) {
            throw new \Exception("Discord webhook URL not configured");
        }

        $payload = [
            'embeds' => [
                [
                    'title' => $message['title'],
                    'description' => $message['message'],
                    'color' => hexdec(str_replace('#', '', $message['color'])),
                    'timestamp' => $message['timestamp'],
                    'footer' => [
                        'text' => 'Uptime Monitor',
                    ],
                ]
            ]
        ];

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)->connectTimeout(10)->post($webhookUrl, $payload);

        if (!$response->successful()) {
            $statusCode = $response->status();
            $errorBody = $response->body();
            throw new \Exception("Discord webhook error (HTTP {$statusCode}): {$errorBody}");
        }
    }

    private function sendSlackTest(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';

        if (empty($webhookUrl)) {
            throw new \Exception("Slack webhook URL not configured");
        }

        $payload = [
            'text' => $message['title'],
            'attachments' => [
                [
                    'text' => $message['message'],
                    'color' => $message['color'],
                    'ts' => now()->timestamp,
                ]
            ]
        ];

        if (!empty($config['channel'])) {
            $payload['channel'] = $config['channel'];
        }

        $response = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30)->connectTimeout(10)->post($webhookUrl, $payload);

        if (!$response->successful()) {
            throw new \Exception("Slack webhook error: " . $response->body());
        }
    }

    private function sendWebhookTest(NotificationChannel $channel, array $message): void
    {
        $config = $channel->config;
        $webhookUrl = $config['webhook_url'] ?? '';
        $method = strtoupper($config['method'] ?? 'POST');

        if (empty($webhookUrl)) {
            throw new \Exception("Webhook URL not configured");
        }

        $payload = $config['payload'] ?? [
            'message' => $message['message'],
            'title' => $message['title'],
            'timestamp' => $message['timestamp'],
            'type' => 'test',
        ];

        // Replace template variables
        $payload = json_decode(
            str_replace(
                ['{{message}}', '{{status}}', '{{monitor_name}}', '{{timestamp}}'],
                [$message['message'], 'test', 'Test Monitor', $message['timestamp']],
                json_encode($payload)
            ),
            true
        );

        $headers = $config['headers'] ?? [];
        
        $request = Http::withOptions([
            'verify' => false, // Disable SSL verification for local development
        ])->timeout(30);
        
        foreach ($headers as $key => $value) {
            $request = $request->withHeader($key, $value);
        }

        $response = $request->send($method, $webhookUrl, ['json' => $payload]);

        if (!$response->successful()) {
            throw new \Exception("Webhook error: " . $response->body());
        }
    }

    /**
     * Connect/Setup Telegram bot webhook and test connection
     */
    public function connectTelegram(Request $request, NotificationChannel $notificationChannel): JsonResponse
    {
        if ($notificationChannel->type !== 'telegram') {
            return response()->json([
                'success' => false,
                'message' => 'This action is only for Telegram channels'
            ], 400);
        }

        try {
            $config = $notificationChannel->config;
            $botToken = $config['bot_token'] ?? '';
            $chatId = $config['chat_id'] ?? '';

            if (empty($botToken)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Bot token not configured'
                ], 400);
            }

            // Get bot info to verify token
            $botInfoResponse = Http::withOptions(['verify' => false])
                ->timeout(10)
                ->get("https://api.telegram.org/bot{$botToken}/getMe");

            if (!$botInfoResponse->successful()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid bot token'
                ], 400);
            }

            $botInfo = $botInfoResponse->json();
            $botUsername = $botInfo['result']['username'] ?? 'Unknown';

            // Determine backend domain/URL from request, saved channel config, or smart APP_URL fallback
            $rawWebhookBase = $request->input('webhook_url') ?: $request->input('domain');
            if (empty($rawWebhookBase) && !empty($config['webhook_domain'])) {
                $rawWebhookBase = $config['webhook_domain'];
            }
            if (empty($rawWebhookBase)) {
                $appUrl = config('app.url');
                if (strpos($appUrl, '://app.') !== false) {
                    $rawWebhookBase = str_replace('://app.', '://api.', $appUrl);
                } else {
                    $rawWebhookBase = $appUrl;
                }
            }

            $webhookBaseUrl = $this->normalizeWebhookBaseUrl($rawWebhookBase);
            if (empty($webhookBaseUrl) || !filter_var($webhookBaseUrl, FILTER_VALIDATE_URL)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Domain / URL backend tidak valid. Contoh: https://api.domainanda.com'
                ], 422);
            }

            $parsedWebhook = parse_url($webhookBaseUrl);
            $scheme = strtolower($parsedWebhook['scheme'] ?? '');
            $host = strtolower($parsedWebhook['host'] ?? '');
            if ($scheme !== 'https' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Webhook Telegram wajib menggunakan domain/DNS HTTPS publik (bukan http:// atau localhost). Contoh: https://api.domainanda.com'
                ], 422);
            }

            $webhookUrl = $webhookBaseUrl . '/api/telegram/webhook';

            Log::info('Setting up Telegram webhook', [
                'channel_id' => $notificationChannel->id,
                'webhook_url' => $webhookUrl
            ]);

            $webhookResponse = Http::withOptions(['verify' => false])
                ->timeout(30)
                ->post("https://api.telegram.org/bot{$botToken}/setWebhook", [
                    'url' => $webhookUrl,
                    'allowed_updates' => ['message', 'callback_query'],
                    'drop_pending_updates' => false
                ]);

            if (!$webhookResponse->successful()) {
                $error = $webhookResponse->json();
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to set webhook: ' . ($error['description'] ?? 'Unknown error')
                ], 500);
            }

            // Persist the configured backend domain quietly so toggle/edit keeps using it
            $updatedConfig = is_array($config) ? $config : [];
            $updatedConfig['webhook_domain'] = $webhookBaseUrl;
            $notificationChannel->updateQuietly(['config' => $updatedConfig]);

            // Get webhook info to verify
            $webhookInfoResponse = Http::withOptions(['verify' => false])
                ->timeout(10)
                ->get("https://api.telegram.org/bot{$botToken}/getWebhookInfo");

            $webhookInfo = $webhookInfoResponse->json()['result'] ?? [];

            // Send confirmation message if chat_id is set
            if (!empty($chatId)) {
                try {
                    $e = fn (?string $val) => htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $message = "✅ <b>Bot Connected Successfully!</b>\n\n";
                    $message .= "🤖 <b>Bot:</b> @" . $e($botUsername) . "\n";
                    $message .= "🌐 <b>Backend:</b> <code>" . $e($webhookBaseUrl) . "</code>\n";
                    $message .= "🔗 <b>Webhook:</b> <code>" . $e($webhookUrl) . "</code>\n\n";
                    $message .= "📱 <b>Available Commands:</b>\n";
                    $message .= "/start - Menu utama\n";
                    $message .= "/status - Status monitor per group\n";
                    $message .= "/incidents - Laporan insiden\n";
                    $message .= "/monitors - Daftar monitor\n";
                    $message .= "/groups - Daftar group monitor\n";
                    $message .= "/uptime - Statistik uptime 24 jam\n";
                    $message .= "/ping - Health check\n";
                    $message .= "/help - Panduan perintah\n\n";
                    $message .= "🎉 <b>Commands are ready to use!</b>";

                    Http::withOptions(['verify' => false])
                        ->timeout(10)
                        ->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                            'chat_id' => $chatId,
                            'text' => $message,
                            'parse_mode' => 'HTML',
                            'disable_web_page_preview' => true,
                        ]);
                } catch (\Exception $e) {
                    // Ignore if message send fails
                    Log::debug('Failed to send connection confirmation', ['error' => $e->getMessage()]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Bot connected successfully! Commands are ready to use.',
                'data' => [
                    'bot_username' => $botUsername,
                    'webhook_domain' => $webhookBaseUrl,
                    'webhook_url' => $webhookInfo['url'] ?? $webhookUrl,
                    'webhook_set' => !empty($webhookInfo['url']),
                    'pending_updates' => $webhookInfo['pending_update_count'] ?? 0,
                    'commands_ready' => true,
                    'last_error' => $webhookInfo['last_error_message'] ?? null
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Telegram connection failed', [
                'channel_id' => $notificationChannel->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage()
            ], 500);
        }
    }

    private function normalizeWebhookBaseUrl(?string $raw): string
    {
        $url = trim((string) $raw);
        if ($url === '') {
            return '';
        }

        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }

        $url = rtrim($url, '/');
        $url = preg_replace('#/api/telegram/webhook$#i', '', $url);
        $url = preg_replace('#/api$#i', '', $url);

        return rtrim((string) $url, '/');
    }
}
