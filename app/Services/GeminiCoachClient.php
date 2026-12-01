<?php

namespace App\Services;

use App\Exceptions\ProviderPermanentFailure;
use App\Exceptions\ProviderRateLimited;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GeminiCoachClient
{
    public function generate(array $input): array
    {
        $key = config('services.gemini.key');
        $model = config('services.gemini.model');
        if (! $key || ! $model) {
            throw new ProviderPermanentFailure('A chave ou o modelo do Gemini não estão configurados.');
        }
        $response = Http::withToken($key)->timeout(90)->acceptJson()->post('https://generativelanguage.googleapis.com/v1beta/openai/chat/completions', [
            'model' => $model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'Você é um coach de Valorant. Responda em português como JSON com summary, strengths, weaknesses, recommendations e trainingPlan. Use somente as evidências fornecidas. Diferencie métricas da temporada das últimas partidas, indique a cobertura e dados ausentes, sem afirmar que o histórico é completo. Não invente valores, tendências ou comparações globais.'],
                ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
        ]);
        if (! $response->successful()) {
            Log::warning('Falha na resposta do Gemini', ['http_status' => $response->status()]);
        }
        if ($response->status() === 429) {
            $retryAfter = $response->header('Retry-After');
            $delay = is_numeric($retryAfter) ? (int) $retryAfter : ($retryAfter ? max(1, (strtotime($retryAfter) ?: time()) - time()) : 60);
            if ($delay > 120) throw new ProviderPermanentFailure('O coach atingiu o limite de uso. Suas estatísticas estão disponíveis; tente novamente mais tarde.');
            throw new ProviderRateLimited(max(1, $delay), 'Gemini');
        }
        if ($response->clientError()) throw new ProviderPermanentFailure('O Gemini rejeitou a solicitação.');
        if (! $response->successful()) throw new RuntimeException('Não foi possível gerar o relatório de IA.');
        $content = $response->json('choices.0.message.content');
        $report = is_string($content) ? json_decode($content, true) : null;
        if (! is_array($report) || ! is_string($report['summary'] ?? null)) throw new RuntimeException('O relatório de IA é inválido.');
        foreach (['strengths', 'weaknesses', 'recommendations', 'trainingPlan'] as $field) {
            if (! is_array($report[$field] ?? null)) throw new RuntimeException('O relatório de IA está incompleto.');
        }
        return ['report' => $report, 'usage' => $response->json('usage')];
    }
}
