<?php

namespace App\Services\WhatsApp\Incoming;

class EvolutionApiAdapter implements IncomingMessageAdapter
{
    private const TEXT_TYPES = ['conversation', 'extendedtextmessage', 'text', 'message'];

    public function provider(): string
    {
        return 'evolution';
    }

    public function supports(array $payload): bool
    {
        return $this->isMessageEvent($payload);
    }

    public function normalize(array $payload): ?IncomingMessage
    {
        if (! $this->isMessageEvent($payload)) {
            return null;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        if (! is_array($data)) {
            return null;
        }

        $key = is_array($data['key'] ?? null) ? $data['key'] : [];

        $remoteJid = $this->stringOrNull(
            $key['remoteJid'] ?? $key['remote_jid'] ?? $data['remoteJid'] ?? $data['remote_jid'] ?? $data['from'] ?? $data['sender'] ?? null
        );

        $remoteJidAlt = $this->stringOrNull(
            $key['remoteJidAlt'] ?? $key['remote_jid_alt'] ?? $data['remoteJidAlt'] ?? $data['remote_jid_alt'] ?? null
        );

        $senderPn = $this->stringOrNull(
            $key['senderPn'] ?? $key['sender_pn'] ?? $key['participantPn'] ?? $data['senderPn'] ?? $data['sender_pn'] ?? $data['participantPn'] ?? $data['participant'] ?? null
        );

        $participant = $this->stringOrNull(
            $key['participant'] ?? $data['participant'] ?? null
        );

        $participantAlt = $this->stringOrNull(
            $key['participantAlt'] ?? $key['participant_alt'] ?? $data['participantAlt'] ?? $data['participant_alt'] ?? null
        );

        $senderLid = $this->stringOrNull(
            $key['senderLid'] ?? $key['sender_lid'] ?? $data['senderLid'] ?? $data['sender_lid'] ?? null
        );

        $addressedTo = $this->stringOrNull(
            $key['addressedTo'] ?? $key['addressed_to'] ?? $data['addressedTo'] ?? $data['addressed_to'] ?? null
        );

        if (
            ($remoteJid !== null && $this->isGroupOrBroadcast($remoteJid))
            || ($remoteJidAlt !== null && $this->isGroupOrBroadcast($remoteJidAlt))
        ) {
            return null;
        }

        $fromMe = $this->boolValue($key['fromMe'] ?? $key['from_me'] ?? $data['fromMe'] ?? $data['from_me'] ?? false);

        $messageType = $this->stringOrNull(
            $data['messageType'] ?? $data['message_type'] ?? $payload['messageType'] ?? null
        );

        $message = is_array($data['message'] ?? null) ? $this->unwrapMessage($data['message']) : [];

        $isMedia = $this->isMediaMessage($messageType, $message);
        $media = $this->extractMedia($messageType, $message);
        $location = $this->extractLocation($message);
        $text = $this->extractText($message, $data);

        if (($text === null || trim($text) === '') && $location !== []) {
            $text = 'ubicacion compartida';
        }

        if (($text === null || trim($text) === '') && $isMedia) {
            $text = 'comprobante de pago';
        }

        if ($text === null || trim($text) === '') {
            return null;
        }

        if (! $this->isTextType($messageType, $message) && ! $isMedia && $location === []) {
            return null;
        }

        return new IncomingMessage(
            provider: $this->provider(),
            event: $this->stringOrNull($payload['event'] ?? $payload['type'] ?? null),
            messageId: $this->stringOrNull($key['id'] ?? $data['id'] ?? $data['messageId'] ?? $data['message_id'] ?? null),
            fromMe: $fromMe,
            phone: $this->extractPhoneFromCandidates([
                $remoteJidAlt,
                $senderPn,
                $participantAlt,
                $remoteJid,
                $participant,
                $addressedTo,
                $this->stringOrNull($data['remoteJidAlt'] ?? $data['remote_jid_alt'] ?? null),
                $this->stringOrNull($data['senderPn'] ?? $data['sender_pn'] ?? $data['participantPn'] ?? null),
                $this->stringOrNull($data['from'] ?? $data['sender'] ?? null),
            ]),
            remoteJid: $remoteJid,
            instance: $this->stringOrNull(
                $payload['instance'] ?? $payload['instanceName'] ?? $payload['instance_name'] ?? $data['instance'] ?? $data['instanceName'] ?? $data['instance_name'] ?? null
            ),
            messageType: $messageType,
            text: trim($text),
            pushName: $this->stringOrNull($data['pushName'] ?? $data['push_name'] ?? null),
            raw: $payload,
            destinationJid: $this->destinationJid([
                $remoteJidAlt,
                $senderPn,
                $participantAlt,
                $remoteJid,
                $participant,
                $senderLid,
                $addressedTo,
            ]),
            media: $media,
            location: $location,
        );
    }

    /**
     * Coordenadas de un mensaje locationMessage / liveLocationMessage de
     * WhatsApp. Devuelve [] cuando el mensaje no trae una ubicación válida.
     *
     * @return array{latitude: float, longitude: float}|array{}
     */
    private function extractLocation(array $message): array
    {
        foreach (['locationMessage', 'liveLocationMessage', 'location', 'liveLocation'] as $key) {
            $node = $message[$key] ?? null;

            if (! is_array($node)) {
                continue;
            }

            $latitude = $node['degreesLatitude'] ?? $node['latitude'] ?? $node['lat'] ?? null;
            $longitude = $node['degreesLongitude'] ?? $node['longitude'] ?? $node['lng'] ?? $node['lon'] ?? null;

            if (! is_numeric($latitude) || ! is_numeric($longitude)) {
                continue;
            }

            $latitude = (float) $latitude;
            $longitude = (float) $longitude;

            if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
                continue;
            }

            return [
                'latitude' => $latitude,
                'longitude' => $longitude,
            ];
        }

        return [];
    }

    /**
     * Referencia del adjunto recibido (imagen/documento) para registrar el
     * comprobante aunque el texto o caption no hable de pago.
     *
     * @return array<string, mixed>
     */
    private function extractMedia(?string $messageType, array $message): array
    {
        $type = strtolower(trim((string) $messageType));

        if (isset($message['imageMessage']) && is_array($message['imageMessage'])) {
            return [
                'type' => 'image',
                'mimetype' => $this->stringOrNull($message['imageMessage']['mimetype'] ?? null),
                'caption' => $this->stringOrNull($message['imageMessage']['caption'] ?? null),
                'url' => $this->stringOrNull($message['imageMessage']['url'] ?? null),
                'filename' => null,
            ];
        }

        if (isset($message['documentMessage']) && is_array($message['documentMessage'])) {
            return [
                'type' => 'document',
                'mimetype' => $this->stringOrNull($message['documentMessage']['mimetype'] ?? null),
                'caption' => $this->stringOrNull($message['documentMessage']['caption'] ?? null),
                'url' => $this->stringOrNull($message['documentMessage']['url'] ?? null),
                'filename' => $this->stringOrNull(
                    $message['documentMessage']['fileName']
                        ?? $message['documentMessage']['title']
                        ?? null
                ),
            ];
        }

        if (in_array($type, ['imagemessage', 'image'], true)) {
            return ['type' => 'image'];
        }

        if (in_array($type, ['documentmessage', 'document'], true)) {
            return ['type' => 'document'];
        }

        return [];
    }

    private function isMessageEvent(array $payload): bool
    {
        $event = strtolower(trim((string) ($payload['event'] ?? $payload['type'] ?? '')));

        if ($event === '') {
            return true;
        }

        return in_array(str_replace('-', '_', $event), [
            'messages.upsert',
            'messages_upsert',
            'message',
            'message_upsert',
            'messages',
        ], true);
    }

    private function isTextType(?string $messageType, array $message): bool
    {
        $type = strtolower(trim((string) $messageType));

        if ($type === '' || in_array($type, self::TEXT_TYPES, true)) {
            return true;
        }

        return isset($message['conversation'])
            || isset($message['extendedTextMessage']['text'])
            || isset($message['text']);
    }

    private function isMediaMessage(?string $messageType, array $message): bool
    {
        $type = strtolower(trim((string) $messageType));

        if (in_array($type, ['imagemessage', 'image', 'documentmessage', 'document'], true)) {
            return true;
        }

        return isset($message['imageMessage']) || isset($message['documentMessage']);
    }

    private function unwrapMessage(array $message, int $depth = 0): array
    {
        if ($depth >= 5) {
            return $message;
        }

        foreach ([
            'ephemeralMessage',
            'viewOnceMessage',
            'viewOnceMessageV2',
            'viewOnceMessageV2Extension',
            'documentWithCaptionMessage',
            'editedMessage',
            'message',
        ] as $wrapper) {
            $nested = $message[$wrapper]['message'] ?? null;

            if (is_array($nested)) {
                return $this->unwrapMessage($nested, $depth + 1);
            }
        }

        return $message;
    }

    private function extractText(array $message, array $data): ?string
    {
        $candidates = [
            $message['conversation'] ?? null,
            $message['extendedTextMessage']['text'] ?? null,
            $message['text'] ?? null,
            $message['body'] ?? null,
            $message['buttonsResponseMessage']['selectedButtonId'] ?? null,
            $message['listResponseMessage']['singleSelectReply']['selectedRowId'] ?? null,
            $message['templateButtonReplyMessage']['selectedId'] ?? null,
            $message['imageMessage']['caption'] ?? null,
            $message['documentMessage']['caption'] ?? null,
            $data['text'] ?? null,
            $data['body'] ?? null,
            is_string($data['message'] ?? null) ? $data['message'] : null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  array<int, string|null>  $candidates
     */
    private function extractPhoneFromCandidates(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $candidate = $this->normalizeJid($candidate) ?? trim($candidate);

            if (str_contains($candidate, '@') && ! $this->isUserJid($candidate)) {
                continue;
            }

            $digits = preg_replace('/\D+/', '', preg_replace('/@.*/', '', $candidate) ?? '') ?? '';

            if ($digits !== '' && strlen($digits) >= 7) {
                return $digits;
            }
        }

        return '';
    }

    /**
     * Conserva un JID enviable cuando no existe un número telefónico.
     * Evolution v2.x acepta el remoteJid completo como destino en sendText.
     *
     * @param  array<int, string|null>  $candidates
     */
    private function destinationJid(array $candidates): ?string
    {
        $lid = null;

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $jid = $this->normalizeJid($candidate);

            if ($jid === null || ! $this->isSendableJid($jid)) {
                continue;
            }

            if ($this->isUserJid($jid)) {
                return $jid;
            }

            $lid ??= $jid;
        }

        return $lid;
    }

    private function normalizeJid(string $jid): ?string
    {
        $jid = strtolower(trim($jid));

        if ($jid === '') {
            return null;
        }

        $jid = preg_replace('/:\d+@/', '@', $jid) ?? $jid;

        return str_contains($jid, '@') ? $jid : null;
    }

    private function isSendableJid(string $jid): bool
    {
        return (bool) preg_match('/^\d+@(?:lid|s\.whatsapp\.net|c\.us)$/', strtolower($jid));
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'si', 'sí'], true);
        }

        return false;
    }

    private function isUserJid(string $jid): bool
    {
        $jid = strtolower($jid);

        return str_ends_with($jid, '@s.whatsapp.net') || str_ends_with($jid, '@c.us');
    }

    private function isGroupOrBroadcast(string $jid): bool
    {
        $jid = strtolower($jid);

        return str_contains($jid, '@g.us')
            || str_contains($jid, '@broadcast')
            || str_contains($jid, 'status@broadcast')
            || str_contains($jid, '@newsletter');
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
