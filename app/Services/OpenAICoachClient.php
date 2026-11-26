<?php

namespace App\Services;

use App\Exceptions\ProviderPermanentFailure;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OpenAICoachClient
{
    public function generate(array $input): array
    {
        $key = config('services.openai.key');
        $model = config('services.openai.model');
        if (! $key || ! $model) {
            throw new ProviderPermanentFailure('A chave ou o modelo da OpenAI não estão configurados.');
        }
        $response = Http::withToken($key)->timeout(90)->acceptJson()->post('https://api.openai.com/v1/chat/completions', [
            'model' => $model,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'Você é um coach de Valorant. Responda em português como JSON com summary, strengths, weaknesses, recommendations e trainingPlan. Use somente as evidências fornecidas; reconheça amostra limitada e dados ausentes. Não invente comparações globais.'],
                ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
            ],
        ]);
        if ($response->status() === 429 && (in_array($response->json('error.code'), ['insufficient_quota', 'credit_balance_exhausted'], true) || $response->json('error.type') === 'insufficient_quota')) {
            throw new ProviderPermanentFailure('Saldo ou quota da OpenAI esgotado. Verifique o faturamento.');
        }
        if ($response->clientError() && $response->status() !== 429) throw new ProviderPermanentFailure('A OpenAI rejeitou a solicitação.');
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
