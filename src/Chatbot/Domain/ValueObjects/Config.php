<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use stdClass;

#[ORM\Embeddable]
class Config implements JsonSerializable
{
    /** Default values for every config key, used for sanitization and initialization. */
    private const DEFAULTS = [
        // Agent
        'model' => '',
        'system_prompt' => '',

        // Style
        'color_scheme' => 'system',
        'alignment' => 'end',
        'avatar' => null,
        'chat_icon' => null,
        'color_accent' => '#3F4246',
        'color_accent_content' => '#FFFFFF',

        // Content / Spaces
        'spaces_order' => ['home', 'messages', 'help'],
        'spaces_home' => true,
        'spaces_messages' => true,
        'spaces_help' => true,
        'branding' => true,

        // Welcome
        'greeting_message' => 'Hello there',
        'tagline' => 'How can we help?',

        // Apps
        'apps_new_conversation' => true,
        'apps_system_status' => false,
        'apps_recent_messages' => true,
        'system_status_link' => '',

        // Messages
        'initial_messages' => '',
        'show_message_popups' => false,
        'message_popup_delay' => 3,
        'suggested_messages_persistent' => false,
        'suggested_messages' => [],

        // Links
        'links_x' => null,
        'links_facebook' => null,
        'links_instagram' => null,
        'links_tiktok' => null,
        'links_discord' => null,
        'links_linkedin' => null,
        'links_youtube' => null,
        'links_github' => null,
        'links_whatsapp' => null,
        'links_telegram' => null,
        'links_vk' => null,

        // Help
        'help_center_url' => '',
        'help_sections' => [],

        // Privacy / Legal
        'privacy_policy_url' => null,
        'terms_of_service_url' => null,

        // Security
        'origin_verification' => false,
        'trusted_domains' => '',
        'identity_verification' => false,

        // Agent
        'display_name' => '',
        'expertise' => '',
    ];

    /** Allowed values for enum-like config keys. */
    private const ENUMS = [
        'color_scheme' => ['system', 'light', 'dark'],
        'alignment' => ['start', 'end'],
    ];

    #[ORM\Column(type: Types::JSON, name: 'config')]
    public readonly array $data;

    public function __construct(null|array|stdClass $data = null)
    {
        if ($data instanceof stdClass) {
            $data = json_decode(json_encode($data), true);
        }

        $this->data = self::sanitize($data ?? []);
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return $this->data;
    }

    /**
     * Sanitize config data: remove unknown keys, apply type casting,
     * and validate enum-like fields. Always returns a complete config
     * array with every key present.
     */
    private static function sanitize(array $data): array
    {
        // Keep only known keys from incoming data, then merge onto defaults
        $known = array_intersect_key($data, self::DEFAULTS);
        $merged = array_merge(self::DEFAULTS, $known);

        foreach ($merged as $key => &$value) {
            $default = self::DEFAULTS[$key];

            // Enum validation (must come before general string cast)
            if (isset(self::ENUMS[$key])) {
                $value = is_string($value) && in_array($value, self::ENUMS[$key], true)
                    ? $value
                    : $default;
                continue;
            }

            // Type-cast based on the default's type
            if (is_bool($default)) {
                $value = (bool) $value;
            } elseif (is_int($default)) {
                $value = (int) $value;
            } elseif (is_string($default)) {
                $value = is_scalar($value) ? (string) $value : $default;
            } elseif (is_array($default)) {
                $value = is_array($value) ? $value : $default;
            } elseif ($default === null) {
                // Nullable string fields: keep as string if truthy, else null
                $value = (is_string($value) && $value !== '') ? $value : null;
            }
        }

        unset($value);

        return $merged;
    }
}
