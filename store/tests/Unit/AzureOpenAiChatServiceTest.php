<?php

namespace Tests\Unit;

use App\Services\AzureOpenAiChatService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class AzureOpenAiChatServiceTest extends TestCase
{
    public function test_the_offline_conversation_fallback_does_not_leak_account_or_product_data(): void
    {
        $reflection = new ReflectionClass(AzureOpenAiChatService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('buildCasualConversationReply');

        $reply = $method->invoke($service, 'I like your vibe', 'Mela');

        $this->assertSame('Thank you — I like your vibe too. What are we working on today?', $reply);
        $this->assertStringNotContainsString('product', strtolower($reply));
        $this->assertStringNotContainsString('account', strtolower($reply));
    }

    public function test_recent_history_preserves_requirements_beyond_the_old_message_and_character_limits(): void
    {
        $reflection = new ReflectionClass(AzureOpenAiChatService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $requirement = str_repeat('Background context. ', 80) . 'Required: 32 GB RAM and a three-year warranty.';
        $history = [['role' => 'user', 'content' => $requirement]];
        for ($i = 0; $i < 14; $i++) {
            $history[] = ['role' => $i % 2 === 0 ? 'assistant' : 'user', 'content' => "Follow-up {$i}"];
        }

        $messages = $reflection->getMethod('agentHistoryMessages')->invoke($service, $history);

        $this->assertSame($requirement, $messages[0]['content']);
        $this->assertSame('Follow-up 13', $messages[array_key_last($messages)]['content']);
    }
}
