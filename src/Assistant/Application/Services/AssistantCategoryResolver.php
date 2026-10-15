<?php

declare(strict_types=1);

namespace Assistant\Application\Services;

use Category\Domain\Entities\CategoryEntity;
use Category\Domain\Exceptions\CategoryNotAvailableForTargetException;
use Category\Domain\Repositories\CategoryRepositoryInterface;
use Category\Domain\Target;
use Shared\Domain\ValueObjects\Id;

final readonly class AssistantCategoryResolver
{
    public function __construct(
        private CategoryRepositoryInterface $categories,
    ) {
    }

    public function resolve(
        null|Id|CategoryEntity $category
    ): ?CategoryEntity {
        if ($category instanceof Id) {
            $category = $this->categories->ofId($category);
        }

        if (
            $category instanceof CategoryEntity
            && !$category->supports(Target::ASSISTANTS)
        ) {
            throw new CategoryNotAvailableForTargetException(
                Target::ASSISTANTS
            );
        }

        return $category;
    }
}
