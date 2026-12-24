<?php

namespace App\Services;

use App\Support\Ctx;
use App\Support\Fail;
use Illuminate\Support\Facades\Http;

/** WhatsApp Cloud API, Instagram, dan Messenger lewat Graph API milik akun pemilik. */
class Meta
{
    /** Kesalahan yang berarti kampanye harus berhenti, bukan diulang. */
    public const STOP = [131048, 131031, 368, 131042, 132015, 132016, 190, 10, 200];

    public const LATER = [130429, 131056, 4, 80007, 131000, 131016];

    private static function graph(string $host, string $token): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl("https://$host/".config('services.meta.version', 'v26.0'))->withToken($token)->acceptJson()->timeout(20);
    }

    private static function keys(string $p, string ...$need): array
    {
        $k = Ctx::business()->secrets[$p] ?? [];
        foreach ($need as $n) {
            empty($k[$n]) && throw new Fail('Lengkapi kunci '.ucfirst($p).' dulu di Pengaturan, Pesan.');
        }

        return $k;
    }

    /** @return array{id:?string,code:int,error:?string} */
    private static function done(\Illuminate\Http\Client\Response $r): array
    {
        if ($r->successful()) {
            return ['id' => $r->json('messages.0.id') ?? $r->json('message_id'), 'code' => 0, 'error' => null];
        }

        return ['id' => null, 'code' => (int) ($r->json('error.code') ?? $r->status()), 'error' => mb_substr((string) ($r->json('error.error_data.details') ?? $r->json('error.message') ?? 'ditolak'), 0, 250)];
    }

    public static function text(string $channel, string $to, string $text): array
    {
        if ($channel === 'wa') {
            $k = self::keys('whatsapp', 'token', 'phone_number_id');

            return self::done(self::graph('graph.facebook.com', $k['token'])->post("/{$k['phone_number_id']}/messages", ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4000)]]));
        }
        if ($channel === 'ig') {
            $k = self::keys('instagram', 'token');

            return self::done(self::graph('graph.instagram.com', $k['token'])->post('/me/messages', ['recipient' => ['id' => $to], 'message' => ['text' => mb_strcut($text, 0, 990)]]));
        }
        $k = self::keys('messenger', 'token', 'page_id');

        return self::done(self::graph('graph.facebook.com', $k['token'])->post("/{$k['page_id']}/messages", ['recipient' => ['id' => $to], 'messaging_type' => 'RESPONSE', 'message' => ['text' => mb_substr($text, 0, 1900)]]));
    }

    /** Pesan promosi memakai Marketing Messages API, jalur yang disyaratkan Meta untuk promosi. */
    public static function marketing(string $to, string $template, string $lang, array $params): array
    {
        $k = self::keys('whatsapp', 'token', 'phone_number_id');

        return self::done(self::graph('graph.facebook.com', $k['token'])->post("/{$k['phone_number_id']}/marketing_messages", ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'template', 'product_policy' => 'CLOUD_API_FALLBACK',
            'template' => ['name' => $template, 'language' => ['code' => $lang]] + ($params ? ['components' => [['type' => 'body', 'parameters' => array_map(fn ($t) => ['type' => 'text', 'text' => $t], $params)]]] : [])]));
    }

    /** Template promosi yang sudah disetujui Meta. */
    public static function templates(): array
    {
        $k = self::keys('whatsapp', 'token', 'waba_id');
        $r = self::graph('graph.facebook.com', $k['token'])->get("/{$k['waba_id']}/message_templates", ['fields' => 'name,status,category,language,components', 'limit' => 200]);
        $r->successful() || throw new Fail('WhatsApp menolak: '.self::done($r)['error'], 502);

        return array_values(array_map(function ($t) {
            $c = collect($t['components'] ?? []);

            return ['name' => $t['name'], 'language' => $t['language'], 'body' => (string) ($c->firstWhere('type', 'BODY')['text'] ?? ''), 'footer' => (string) ($c->firstWhere('type', 'FOOTER')['text'] ?? ''),
                'buttons' => array_column($c->firstWhere('type', 'BUTTONS')['buttons'] ?? [], 'text'), 'media' => in_array($c->firstWhere('type', 'HEADER')['format'] ?? 'TEXT', ['IMAGE', 'VIDEO', 'DOCUMENT'], true)];
        }, array_filter($r->json('data') ?? [], fn ($t) => ($t['status'] ?? '') === 'APPROVED' && ($t['category'] ?? '') === 'MARKETING')));
    }

    public static function verifyToken(string $businessId): string
    {
        return substr(hash_hmac('sha256', "meta|$businessId", (string) config('app.key')), 0, 32);
    }
}
