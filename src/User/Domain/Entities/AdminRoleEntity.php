<?php

declare(strict_types=1);

namespace User\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\Exceptions\InvalidValueException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Exceptions\SystemAdminRoleImmutableException;
use User\Domain\ValueObjects\AdminPermission;

/**
 * A back-office role: a name, a description and the list of rights it
 * opens. The system role (« Super administrateur ») has every right by
 * construction, those added later included, so its list is never stored.
 */
#[ORM\Entity]
#[ORM\Table(name: 'admin_role')]
#[ORM\UniqueConstraint(name: 'uniq_admin_role_name', columns: ['name'])]
#[ORM\HasLifecycleCallbacks]
class AdminRoleEntity
{
    public const SYSTEM_NAME = 'Super administrateur';

    /** The id the migration gives the system role, the same on every platform. */
    public const SYSTEM_ID = '01999999-0000-7000-8000-00000000a001';

    public const NAME_MAX_LENGTH = 64;
    public const DESCRIPTION_MAX_LENGTH = 255;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\Column(type: Types::STRING, length: self::NAME_MAX_LENGTH)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: self::DESCRIPTION_MAX_LENGTH, nullable: true)]
    private ?string $description = null;

    /** @var list<string> Keys of AdminPermission. */
    #[ORM\Column(type: Types::JSON)]
    private array $permissions = [];

    #[ORM\Column(type: Types::BOOLEAN, name: 'is_system', options: ['default' => false])]
    private bool $isSystem = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    /** @param iterable<AdminPermission> $permissions */
    public function __construct(string $name, ?string $description = null, iterable $permissions = [])
    {
        $this->identifier = new Id();
        $this->createdAt = new DateTimeImmutable();
        $this->rename($name);
        $this->describe($description);
        $this->setPermissions($permissions);
    }

    /** The system role as the migration creates it, for code that needs one without a database. */
    public static function superAdministrator(): self
    {
        $role = new self(self::SYSTEM_NAME, 'Tous les droits, ceux ajoutés plus tard compris.');
        $role->identifier = new Id(self::SYSTEM_ID);
        $role->isSystem = true;

        return $role;
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isSystem(): bool
    {
        return $this->isSystem;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    /** True when the role opens the right, « manage » standing for « view » of the same module. */
    public function allows(AdminPermission $permission): bool
    {
        return $this->allowsKey($permission->value);
    }

    /** The same, by the key of the right, as the templates name it: admin_can('admin.users.manage'). */
    public function allowsKey(string $key): bool
    {
        if ($this->isSystem || in_array($key, $this->permissions, true)) {
            return true;
        }
        // A sensitive action is never implied: only a plain « view » has a « manage » above it.
        return str_ends_with($key, '.view')
            && in_array(substr($key, 0, -5) . '.manage', $this->permissions, true);
    }

    /** @return list<string> The keys, as stored; empty for the system role. */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    /** @param iterable<AdminPermission> $permissions */
    public function setPermissions(iterable $permissions): self
    {
        $this->assertEditable();
        $keys = [];
        foreach ($permissions as $permission) {
            $key = $permission->value;
            $keys[$key] = $key;
            // Checking « manage » checks « view » too, on screen and in storage.
            if (str_ends_with($key, '.manage') && !in_array($key, AdminPermission::SENSITIVE, true)) {
                $view = substr($key, 0, -7) . '.view';
                $keys[$view] = $view;
            }
        }
        $this->permissions = array_values($keys);

        return $this;
    }

    public function rename(string $name): self
    {
        $this->assertEditable();
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new InvalidValueException(sprintf(
                'The role name is required and holds %d characters at most.',
                self::NAME_MAX_LENGTH,
            ));
        }
        $this->name = $name;

        return $this;
    }

    public function describe(?string $description): self
    {
        $this->assertEditable();
        $description = $description === null ? null : trim($description);
        if ($description !== null && mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidValueException(sprintf(
                'The role description holds %d characters at most.',
                self::DESCRIPTION_MAX_LENGTH,
            ));
        }
        $this->description = $description === '' ? null : $description;

        return $this;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }

    private function assertEditable(): void
    {
        if ($this->isSystem) {
            throw new SystemAdminRoleImmutableException();
        }
    }
}
