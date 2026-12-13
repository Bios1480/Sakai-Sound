<?php
declare(strict_types=1);

namespace Sakai\Services;

use Sakai\Http\ApiException;

/** Cliente HTTP de LRCLIB. No requiere API key para uso anónimo normal. */
final class LrclibService
{
    private const BASE_URL = 'https://lrclib.net/api';
    private const USER_AGENT = 'Sakai-Sound/1.0 (https://github.com/Bios1480/Sakai-Sound)';

    /** @return array<int, array{id:int,title:string,artist:string,album:string,hasLyrics:bool}> */
    public function search(string $query, int $limit = 8): array
    {
        $data = $this->request('/search', ['q' => $query]);
        if (!is_array($data)) {
            throw new ApiException('LRCLIB devolvió una respuesta no válida.', 502, ['code' => 'lrclib_invalid_response']);
        }

        $items = [];
        foreach ($data as $track) {
            if (!is_array($track)) continue;
            $id = (int) ($track['id'] ?? 0);
            if ($id < 1) continue;
            $hasLyrics = !empty($track['plainLyrics']) || !empty($track['syncedLyrics']) || !empty($track['instrumental']);
            if (!$hasLyrics) continue;
            $items[] = [
                'id' => $id,
                'title' => (string) ($track['trackName'] ?? $track['name'] ?? 'Sin título'),
                'artist' => (string) ($track['artistName'] ?? 'Artista desconocido'),
                'album' => (string) ($track['albumName'] ?? ''),
                'hasLyrics' => $hasLyrics,
            ];
            if (count($items) >= max(1, min(20, $limit))) break;
        }
        return $items;
    }

    /** @return array{trackId:int,lyrics:string,plainLyrics:string,syncedLyrics:string,copyright:string,instrumental:bool} */
    public function lyrics(int $trackId): array
    {
        if ($trackId < 1) throw new ApiException('La canción solicitada no es válida.', 422);
        $data = $this->request('/get/' . $trackId);
        if (!is_array($data)) {
            throw new ApiException('LRCLIB no encontró letras disponibles para esta canción.', 404, ['code' => 'lyrics_not_found']);
        }

        $plain = trim((string) ($data['plainLyrics'] ?? ''));
        $synced = trim((string) ($data['syncedLyrics'] ?? ''));
        $instrumental = (bool) ($data['instrumental'] ?? false);
        $lyrics = $synced !== '' ? $synced : $plain;
        if ($lyrics === '' && !$instrumental) {
            throw new ApiException('Esta canción no tiene una letra disponible en LRCLIB.', 404, ['code' => 'lyrics_not_found']);
        }

        return [
            'trackId' => $trackId,
            'lyrics' => $instrumental ? 'Esta canción es instrumental.' : $lyrics,
            'plainLyrics' => $plain,
            'syncedLyrics' => $synced,
            'copyright' => 'Letras proporcionadas por LRCLIB',
            'instrumental' => $instrumental,
        ];
    }

    private function request(string $path, array $params = []): array
    {
        $url = self::BASE_URL . $path;
        if ($params !== []) $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => 12,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: " . self::USER_AGENT . "\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach (($http_response_header ?? []) as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int) $match[1];
        }

        if ($body === false) {
            throw new ApiException('No se pudo conectar con LRCLIB. Inténtalo de nuevo.', 502, ['code' => 'lrclib_connection_failed']);
        }
        if ($status === 404) {
            throw new ApiException('LRCLIB no encontró letras para esta canción.', 404, ['code' => 'lyrics_not_found']);
        }
        if ($status === 429) {
            throw new ApiException('LRCLIB recibió demasiadas solicitudes. Espera un momento e inténtalo de nuevo.', 429, ['code' => 'lrclib_rate_limited']);
        }
        if ($status < 200 || $status >= 300) {
            throw new ApiException('LRCLIB no pudo completar la solicitud (HTTP ' . $status . ').', 502, ['code' => 'lrclib_api_error', 'providerStatus' => $status]);
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new ApiException('LRCLIB devolvió una respuesta no válida.', 502, ['code' => 'lrclib_invalid_response']);
        }
        return $data;
    }
}
