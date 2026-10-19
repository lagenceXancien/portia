<?php
declare(strict_types=1);
namespace Microsoft\Application\Import;
use DomainException;
final class SharePointImportContentException extends DomainException
{
    public function __construct(public readonly string $publicCode)
    {
        if (!in_array($publicCode, ['IMPORT_MIME_MISMATCH', 'IMPORT_NO_EXTRACTABLE_TEXT', 'IMPORT_MALWARE_DETECTED'], true)) {
            throw new \InvalidArgumentException('Unsupported import content failure.');
        }
        parent::__construct($publicCode);
    }
}