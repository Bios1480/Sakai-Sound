<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Config\Env;
use Sakai\Http\ApiException;

/** Búsqueda de videos públicos mediante YouTube Data API v3. */
final class YouTubeService
{
    /** @return array{items: array<int, array<string, string>>, nextPageToken: string|null} */
    public function search(string $query, int $limit = 15, ?string $pageToken = null): array
    {
        $apiKey = trim((string) Env::get('YOUTUBE_API_KEY', ''));
        if ($apiKey === '') {
            throw new ApiException('YouTube todavía no está configurado. Añade YOUTUBE_API_KEY al archivo .env.', 503, ['code' => 'youtube_not_configured']);
        }

        $params = [
            'part' => 'snippet',
            'type' => 'video',
            'q' => $query,
            'maxResults' => max(1, min(25, $limit)),
            'regionCode' => strtoupper((string) Env::get('YOUTUBE_REGION', 'BR')),
            'relevanceLanguage' => (string) Env::get('YOUTUBE_LANGUAGE', 'es'),
            'safeSearch' => 'moderate',
            'videoEmbeddable' => 'true',
            'key' => $apiKey,
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $params['pageToken'] = $pageToken;
        }

        $url = 'https://www.googleapis.com/youtube/v3/search?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: Sakai-Sound/1.0\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new ApiException('No se pudo conectar con YouTube. Comprueba la conexión del servidor.', 502, ['code' => 'youtube_connection_failed']);
        }

        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            throw new ApiException('YouTube devolvió una respuesta no válida.', 502, ['code' => 'youtube_invalid_response']);
        }

        if (isset($payload['error'])) {
            $reason = (string) ($payload['error']['errors'][0]['reason'] ?? 'api_error');
            $message = match ($reason) {
                'quotaExceeded', 'dailyLimitExceeded' => 'Se agotó la cuota diaria de búsqueda de YouTube. Inténtalo mañana o revisa Google Cloud Console.',
                'keyInvalid' => 'La clave de YouTube API no es válida. Revísala en el archivo .env.',
                'accessNotConfigured' => 'YouTube Data API v3 no está habilitada en tu proyecto de Google Cloud.',
                default => 'YouTube no pudo completar la búsqueda. Revisa la configuración de la API.',
            };
            $status = (int) ($payload['error']['code'] ?? 502);
            throw new ApiException($message, $status >= 400 && $status <= 599 ? $status : 502, ['code' => 'youtube_' . $reason]);
        }

        $items = [];
        foreach (($payload['items'] ?? []) as $item) {
            $videoId = (string) ($item['id']['videoId'] ?? '');
            $snippet = $item['snippet'] ?? [];
            if ($videoId === '') continue;
            $thumbnails = $snippet['thumbnails'] ?? [];
            $thumbnail = $thumbnails['high']['url'] ?? $thumbnails['medium']['url'] ?? $thumbnails['default']['url'] ?? '';
            $items[] = [
                'id' => $videoId,
                'title' => (string) ($snippet['title'] ?? 'Sin título'),
                'channel' => (string) ($snippet['channelTitle'] ?? 'YouTube'),
                'description' => (string) ($snippet['description'] ?? ''),
                'thumbnail' => (string) $thumbnail,
                'publishedAt' => (string) ($snippet['publishedAt'] ?? ''),
                'url' => 'https://www.youtube.com/watch?v=' . rawurlencode($videoId),
                'embedUrl' => 'https://www.youtube-nocookie.com/embed/' . rawurlencode($videoId),
                'source' => 'youtube',
            ];
        }

        return ['items' => $items, 'nextPageToken' => isset($payload['nextPageToken']) ? (string) $payload['nextPageToken'] : null];
    }
}
