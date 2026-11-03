<?php

namespace App\Services;

use App\Ai\AiClient;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Legacy chat/journal/voice entry points, now routed through App\Ai\AiClient so every call
 * uses the configured cheap models, capped output and the ai_usage_logs table.
 */
class OpenAiService
{
    public function __construct(protected AiClient $client)
    {
    }

    public function generateChatResponse(array $formattedHistory)
    {
        try {
            $content = $this->client->chatMessages('chat.reply', $formattedHistory, AiClient::TIER_MINI, 0.3, 120, true);
        } catch (\Throwable $e) {
            return null;
        }

        return json_decode($content, true);
    }

    public function transcribe($filePath)
    {
        return $this->client->transcribe('chat.transcribe', $filePath, basename($filePath));
    }

    public function speak($text)
    {
        $audio = $this->client->speak('chat.speak', $text);
        if ($audio === null) {
            return null;
        }

        $filePath = 'voice_messages/ai_response_' . Str::random(20) . '.mp3';
        Storage::disk('public')->put($filePath, $audio);

        return $filePath;
    }

    public function analyze($text, $type = 'daily')
    {
        $systemPrompt = "You are an empathetic mental health journaling assistant.";

        if ($type === 'weekly') {
            $systemPrompt .= " Identify main emotional themes, highlight progress, and write a gentle 3-sentence reflection under 80 words.";
        } else {
            $systemPrompt .= " Provide a short, supportive reflection on this journal entry in under 50 words.";
        }

        return $this->client->chatMessages('journal.' . $type, [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => mb_substr((string) $text, 0, 1200)],
        ], AiClient::TIER_MINI, 0.5, (int) config('openai.journal_max_tokens', 120));
    }
}
