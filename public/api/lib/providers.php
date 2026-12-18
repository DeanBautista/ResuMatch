<?php
/**
 * api/lib/providers.php
 *
 * Low-level HTTP calls to Groq and Gemini. Extracted from analyze.php so
 * run_analysis.php (shared by analyze.php and rerun.php) can use them
 * without duplication.
 *
 * Both functions return the same shape as before:
 *   ['httpCode' => int, 'rawText' => string|null, 'error' => string|null]
 * plus one optional extra key:
 *   'retryAfter' => int|null   (seconds, when the provider sent a Retry-After header)
 *
 * Models (free-tier only). Override without editing code by setting the
 * GROQ_MODEL / GEMINI_MODEL environment variables:
 *   Groq   : openai/gpt-oss-120b (default), openai/gpt-oss-20b, qwen/qwen3.8-27b
 *   Gemini : gemini-3.8-flash (default), gemini-3.5-flash-lite
 *
 * NOTE: Groq's free plan allows about 8,000 tokens per minute per model
 * (input + output). Long resume + job description prompts can exceed that
 * and come back as HTTP 413 / 429.
 */

/**
 * Reads a model name from the environment, falling back to a default.
 */
function providerModel(string $envName, string $default): string
{
    $value = getenv($envName);
    return ($value !== false && $value !== '') ? $value : $default;
}

/**
 * Builds the standard return shape.
 */
function providerResult(int $httpCode, ?string $rawText, ?string $error, ?int $retryAfter = null): array
{
    return [
        'httpCode'   => $httpCode,
        'rawText'    => $rawText,
        'error'      => $error,
        'retryAfter' => $retryAfter,
    ];
}

/**
 * Shared JSON POST helper used by both providers.
 *
 * Returns ['httpCode' => int, 'data' => array|null, 'error' => string|null, 'retryAfter' => int|null]
 * 'error' is already set for transport failures, timeouts, encoding failures
 * and non-200 responses, so callers only need to parse the success payload.
 */
function postJson(string $url, array $headers, array $payload, int $timeout, string $label): array
{
    // Resume text pulled from PDF/DOCX often contains invalid UTF-8. Substitute
    // bad bytes instead of letting json_encode() fail and send an empty body.
    try {
        $body = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return [
            'httpCode'   => 0,
            'data'       => null,
            'error'      => "Could not encode {$label} request: " . $e->getMessage(),
            'retryAfter' => null,
        ];
    }

    $retryAfter = null;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        // Capture Retry-After so callers can back off on 429s.
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$retryAfter) {
            if (stripos($line, 'retry-after:') === 0) {
                $retryAfter = (int) ceil((float) trim(substr($line, 12)));
            }
            return strlen($line);
        },
    ]);

    $response  = curl_exec($ch);
    $httpCode  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    $curlErrno = curl_errno($ch);

    if ($curlErrno === CURLE_OPERATION_TIMEDOUT) {
        return [
            'httpCode'   => 408,
            'data'       => null,
            'error'      => "{$label} request timed out.",
            'retryAfter' => null,
        ];
    }

    if ($curlError) {
        return [
            'httpCode'   => 0,
            'data'       => null,
            'error'      => "Upstream request failed: {$curlError}",
            'retryAfter' => null,
        ];
    }

    $data = json_decode((string) $response, true);

    if ($httpCode !== 200) {
        $msg = $data['error']['message'] ?? "{$label} API returned HTTP {$httpCode}";
        return [
            'httpCode'   => $httpCode,
            'data'       => null,
            'error'      => $msg,
            'retryAfter' => $retryAfter,
        ];
    }

    return [
        'httpCode'   => $httpCode,
        'data'       => is_array($data) ? $data : null,
        'error'      => null,
        'retryAfter' => $retryAfter,
    ];
}

/**
 * Calls Gemini's generateContent endpoint.
 * Returns ['httpCode' => int, 'rawText' => string|null, 'error' => string|null, 'retryAfter' => int|null]
 */
function callGemini(string $apiKey, string $prompt): array
{
    // Pinned to an explicit model ID (not a '-latest' alias) so it can't
    // silently repoint to a different model or quota tier later.
    // Free-tier alternative with a lighter footprint: gemini-3.5-flash-lite
    $model = providerModel('GEMINI_MODEL', 'gemini-3.8-flash');

    $payload = [
        'contents' => [
            ['parts' => [['text' => $prompt]]],
        ],
        'generationConfig' => [
            'responseMimeType' => 'application/json',
            // Counts thinking tokens too, so keep it generous.
            'maxOutputTokens'  => 8192,
            // temperature / topP / topK intentionally omitted: Gemini 3.x models
            // are tuned for their default sampling settings. Add them back here
            // only if you need to experiment.
        ],
    ];

    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

    $res = postJson($url, ['x-goog-api-key: ' . $apiKey], $payload, 40, 'Gemini');

    if ($res['error'] !== null) {
        return providerResult($res['httpCode'], null, $res['error'], $res['retryAfter']);
    }

    $data      = $res['data'];
    $candidate = $data['candidates'][0] ?? null;

    // No candidate usually means the prompt itself was blocked.
    if ($candidate === null) {
        $block = $data['promptFeedback']['blockReason'] ?? null;
        $msg   = $block ? "Gemini blocked the prompt ({$block})." : 'Unexpected Gemini response shape.';
        return providerResult(502, null, $msg);
    }

    // Join all non-thinking text parts.
    $rawText = '';
    foreach (($candidate['content']['parts'] ?? []) as $part) {
        if (!empty($part['thought'])) {
            continue;
        }
        $rawText .= $part['text'] ?? '';
    }

    $finish = $candidate['finishReason'] ?? 'STOP';

    if ($finish === 'MAX_TOKENS') {
        return providerResult(502, null, 'Gemini response was cut off (token limit reached).');
    }

    if ($rawText === '') {
        $msg = $finish !== 'STOP'
            ? "Gemini returned no text (finish reason: {$finish})."
            : 'Unexpected Gemini response shape.';
        return providerResult(502, null, $msg);
    }

    return providerResult($res['httpCode'], $rawText, null);
}

/**
 * Calls Groq's OpenAI-compatible chat completions endpoint.
 * Returns ['httpCode' => int, 'rawText' => string|null, 'error' => string|null, 'retryAfter' => int|null]
 */
function callGroq(string $apiKey, string $prompt): array
{
    // llama-3.3-70b-versatile was retired by Groq (Aug 2026).
    // Other free options: openai/gpt-oss-20b (faster), qwen/qwen3.8-27b
    $model = providerModel('GROQ_MODEL', 'openai/gpt-oss-120b');

    // Counts toward Groq's per-minute token limit on the free plan, so keep it
    // only as large as your JSON output really needs.
    $maxTokens = (int) providerModel('GROQ_MAX_TOKENS', '3000');

    $payload = [
        'model' => $model,
        'messages' => [
            [
                'role'    => 'system',
                'content' => 'You output ONLY valid JSON. No markdown fences, no commentary, no text before or after the JSON object.',
            ],
            [
                'role'    => 'user',
                'content' => $prompt,
            ],
        ],
        'temperature'           => 0,
        'seed'                  => 42, // best-effort determinism, not a guarantee
        'response_format'       => ['type' => 'json_object'],
        'max_completion_tokens' => $maxTokens,
    ];

    // gpt-oss models always reason; 'low' keeps it fast and saves tokens.
    if (strpos($model, 'openai/gpt-oss') === 0) {
        $payload['reasoning_effort'] = 'low';
    }

    $res = postJson(
        'https://api.groq.com/openai/v1/chat/completions',
        ['Authorization: Bearer ' . $apiKey],
        $payload,
        40,
        'Groq'
    );

    if ($res['error'] !== null) {
        return providerResult($res['httpCode'], null, $res['error'], $res['retryAfter']);
    }

    $choice  = $res['data']['choices'][0] ?? null;
    $rawText = $choice['message']['content'] ?? null;
    $finish  = $choice['finish_reason'] ?? null;

    if ($finish === 'length') {
        return providerResult(502, null, 'Groq response was cut off (token limit reached).');
    }

    if ($rawText === null || $rawText === '') {
        return providerResult(502, null, 'Unexpected Groq response shape.');
    }

    return providerResult($res['httpCode'], $rawText, null);
}