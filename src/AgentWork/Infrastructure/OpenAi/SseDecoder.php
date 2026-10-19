<?php
declare(strict_types=1);
namespace AgentWork\Infrastructure\OpenAi;
use AgentWork\Domain\MissionException;
final class SseDecoder
{
    private string $buffer = '';
    public function push(string $bytes): array
    {
        $this->buffer .= $bytes;
        if (strlen($this->buffer) > 2097152) { throw new MissionException('provider_event_too_large'); }
        $events = [];
        while (preg_match('/\r?\n\r?\n/', $this->buffer, $match, PREG_OFFSET_CAPTURE)) {
            $end = $match[0][1]; $frame = substr($this->buffer, 0, $end); $this->buffer = substr($this->buffer, $end + strlen($match[0][0]));
            $data = [];
            foreach (preg_split('/\r?\n/', $frame) as $line) { if (str_starts_with($line, 'data:')) { $data[] = ltrim(substr($line, 5), ' '); } }
            if ($data === [] || implode("\n", $data) === '[DONE]') { continue; }
            $event = json_decode(implode("\n", $data), true, 512, JSON_THROW_ON_ERROR);
            if (is_array($event) && is_string($event['type'] ?? null)) { $events[] = $event; }
        }
        return $events;
    }
}
