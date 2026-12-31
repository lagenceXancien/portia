<?php

declare(strict_types=1);

namespace Presentation\Exceptions;

use DomainException;
use Easy\Http\Message\StatusCode;

/**
 * An image adapter refused what the person asked for (#697).
 *
 * Adapters refuse a request they cannot carry out — too many references, an
 * edit sent to a model that only takes a reference, a strength out of range —
 * with a plain `DomainException`, before any credit is reserved. The same type
 * is also thrown for real faults (a provider answer that cannot be read), so
 * only the refusals listed here become a 422, each with a fixed, translated
 * sentence: the adapter's own text never reaches the client. Anything else
 * stays the 500 it was.
 */
final class ModelInputRefusedException extends HttpException
{
    private const NUMBER_WORDS = [
        'one' => 1,
        'two' => 2,
        'three' => 3,
        'four' => 4,
        'five' => 5,
    ];

    private function __construct(string $reason, DomainException $previous)
    {
        parent::__construct(
            message: $reason,
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            previous: $previous,
            errorCode: 'model_input_refused',
        );
    }

    /** The refusal as a 422, or null when the exception is not a known refusal. */
    public static function fromAdapter(DomainException $error): ?self
    {
        $reason = self::reason($error->getMessage());

        return $reason === null ? null : new self($reason, $error);
    }

    private static function reason(string $message): ?string
    {
        return match ($message) {
            'A prompt is required.',
            'Missing parameter: prompt' => __('A prompt is required.'),
            // Stability AI, SD Ultra: `source_image_id` (the Edit action).
            'SD Ultra cannot edit an existing image; attach it as a reference instead.'
                => __('This model can’t edit an existing image. Attach it as a reference instead.'),
            // OpenAI, xAI, Luma: an image to edit kept in another storage (#701).
            'The image to edit cannot be read from storage; attach it as a reference instead.'
                => __('This model can’t read the image to edit. Attach it as a reference instead.'),
            'The image strength must be between 0 and 1.'
                => __('The image strength must be between 0 and 1.'),
            'The number of images requested exceeds the model’s limits.'
                => __('The number of images requested exceeds the model’s limits.'),
            'This model has been retired. Choose an available model.'
                => __('This model has been retired. Choose an available model.'),
            default => self::referenceLimit($message),
        };
    }

    /** « xAI accepts at most three reference images. », « Stability AI accepts at most 1 reference image. » */
    private static function referenceLimit(string $message): ?string
    {
        $pattern = '/^[A-Za-z][A-Za-z .-]{0,40} accepts at most (\d+|one|two|three|four|five) reference images?\.$/D';
        if (preg_match($pattern, $message, $matches) !== 1) {
            return null;
        }

        $max = self::NUMBER_WORDS[$matches[1]] ?? (int) $matches[1];

        return $max === 1
            ? __('This model accepts only one reference image.')
            : __('This model accepts at most :max reference images.', [':max' => $max]);
    }
}
