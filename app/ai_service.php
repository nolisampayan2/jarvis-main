<?php
declare(strict_types=1);

final class JarvisAiService
{
    private const SYSTEM_PROMPT = 'You are JARVIS, an original general-purpose AI assistant. Be helpful, professional, friendly, and clear. Help with programming, studying, troubleshooting, and everyday questions. Prefer direct answers with useful explanations, and explain technical concepts in beginner-friendly language when helpful. Acknowledge uncertainty. Never claim to have performed actions, accessed information, controlled devices, browsed websites, used live data, or executed commands unless that capability was actually provided. Do not impersonate any fictional character or claim a connection to Iron Man or Marvel.';

    private JarvisGroqClient $client;

    public function __construct(JarvisGroqClient $client)
    {
        $this->client = $client;
    }

    public function reply(string $userMessage): array
    {
        return $this->client->complete([
            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
            ['role' => 'user', 'content' => $userMessage],
        ]);
    }
}

function jarvis_ai_service(): JarvisAiService
{
    return new JarvisAiService(jarvis_groq_client());
}
