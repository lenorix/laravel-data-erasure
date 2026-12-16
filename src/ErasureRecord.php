<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;
use JsonException;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\Exceptions\InvalidErasureRecordException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

/**
 * Portable, immutable representation of an erasure request.
 *
 * It is the single shape shared by the model, the journal, imports and
 * exports. Every date is UTC at second precision and the id is a lowercase ULID.
 */
final readonly class ErasureRecord
{
    public const VERSION = 1;

    public const MAX_PAYLOAD_BYTES = 65536;

    /** Fields that define the request and must match between representations. */
    public const IDENTITY_FIELDS = [
        'id', 'group_id', 'connection', 'container', 'model', 'record_id', 'strategy', 'payload', 'effective_at',
    ];

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    /**
     * @param  array<array-key, mixed>|null  $payload
     */
    private function __construct(
        public string $id,
        public string $connection,
        public string $container,
        public ?string $model,
        public string $recordId,
        public ErasureStrategy $strategy,
        public ?array $payload,
        public CarbonImmutable $effectiveAt,
        public ?CarbonImmutable $executedAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
        public ?CarbonImmutable $deletedAt,
        public ?string $groupId = null,
    ) {}

    /**
     * @param  array<array-key, mixed>|null  $payload
     */
    public static function make(
        string $id,
        string $connection,
        string $container,
        ?string $model,
        string $recordId,
        ErasureStrategy $strategy,
        ?array $payload,
        DateTimeInterface $effectiveAt,
        ?DateTimeInterface $executedAt,
        DateTimeInterface $createdAt,
        DateTimeInterface $updatedAt,
        ?DateTimeInterface $deletedAt,
        ?string $groupId = null,
    ): self {
        if (! Str::isUlid($id)) {
            throw InvalidErasureRecordException::because("The id [{$id}] is not a valid ULID.");
        }

        if ($groupId !== null && ! Str::isUlid($groupId)) {
            throw InvalidErasureRecordException::because("The group id [{$groupId}] is not a valid ULID.");
        }

        if (preg_match('/^[A-Za-z0-9_.\-]{1,100}$/', $connection) !== 1) {
            throw InvalidErasureRecordException::because('The connection name is not valid.');
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]{0,190}$/', $container) !== 1) {
            throw InvalidErasureRecordException::because('The container name is not valid.');
        }

        if ($model !== null && preg_match('/^[A-Za-z0-9_\\\\.\-]{1,191}$/', $model) !== 1) {
            throw InvalidErasureRecordException::because('The model name is not valid.');
        }

        if ($recordId === '' || strlen($recordId) > 191 || preg_match('/[\x00-\x1F\x7F]/', $recordId) === 1) {
            throw InvalidErasureRecordException::because('The record id must be 1 to 191 printable characters.');
        }

        self::assertPayload($strategy, $payload);

        return new self(
            id: strtolower($id),
            connection: $connection,
            container: $container,
            model: $model,
            recordId: $recordId,
            strategy: $strategy,
            payload: $payload,
            effectiveAt: self::normalize($effectiveAt),
            executedAt: $executedAt === null ? null : self::normalize($executedAt),
            createdAt: self::normalize($createdAt),
            updatedAt: self::normalize($updatedAt),
            deletedAt: $deletedAt === null ? null : self::normalize($deletedAt),
            groupId: $groupId === null ? null : strtolower($groupId),
        );
    }

    public static function fromModel(ErasureRequest $request): self
    {
        return self::make(
            id: $request->id,
            connection: $request->connection,
            container: $request->container,
            model: $request->model,
            recordId: $request->record_id,
            strategy: $request->strategy,
            payload: $request->payload,
            effectiveAt: $request->effective_at,
            executedAt: $request->executed_at,
            createdAt: $request->created_at,
            updatedAt: $request->updated_at,
            deletedAt: $request->deleted_at,
            groupId: $request->group_id,
        );
    }

    /**
     * Builds a record from a decoded journal line. Unknown keys (such as the
     * reserved `hash`) are ignored.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $version = $data['version'] ?? null;

        if ($version !== self::VERSION) {
            throw InvalidErasureRecordException::because('Unsupported journal format version.');
        }

        foreach (['id', 'connection', 'container', 'model', 'record_id', 'strategy', 'payload', 'effective_at', 'executed_at', 'created_at', 'updated_at', 'deleted_at'] as $key) {
            if (! array_key_exists($key, $data)) {
                throw InvalidErasureRecordException::because("The field [{$key}] is missing.");
            }
        }

        $strategy = is_string($data['strategy']) ? ErasureStrategy::tryFrom($data['strategy']) : null;

        if ($strategy === null) {
            throw InvalidErasureRecordException::because('The strategy is not valid.');
        }

        $payload = $data['payload'];

        if ($payload !== null && ! is_array($payload)) {
            throw InvalidErasureRecordException::because('The payload must be an object or null.');
        }

        return self::make(
            id: self::string($data, 'id'),
            connection: self::string($data, 'connection'),
            container: self::string($data, 'container'),
            model: self::nullableString($data, 'model'),
            recordId: self::string($data, 'record_id'),
            strategy: $strategy,
            payload: $payload,
            effectiveAt: self::date($data, 'effective_at'),
            executedAt: self::nullableDate($data, 'executed_at'),
            createdAt: self::date($data, 'created_at'),
            updatedAt: self::date($data, 'updated_at'),
            deletedAt: self::nullableDate($data, 'deleted_at'),
            groupId: array_key_exists('group_id', $data) ? self::nullableString($data, 'group_id') : null,
        );
    }

    public static function fromJsonLine(string $line): self
    {
        try {
            $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidErasureRecordException::because('The line is not valid JSON: '.$exception->getMessage());
        }

        if (! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw InvalidErasureRecordException::because('The line is not a JSON object.');
        }

        return self::fromArray($decoded);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'id' => $this->id,
            'group_id' => $this->groupId,
            'connection' => $this->connection,
            'container' => $this->container,
            'model' => $this->model,
            'record_id' => $this->recordId,
            'strategy' => $this->strategy->value,
            'payload' => $this->payload,
            'effective_at' => self::format($this->effectiveAt),
            'executed_at' => $this->executedAt === null ? null : self::format($this->executedAt),
            'created_at' => self::format($this->createdAt),
            'updated_at' => self::format($this->updatedAt),
            'deleted_at' => $this->deletedAt === null ? null : self::format($this->deletedAt),
        ];
    }

    /**
     * One journal line, without the trailing newline.
     */
    public function toJsonLine(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Attributes to persist this record with the ErasureRequest model.
     *
     * @return array<string, mixed>
     */
    public function toModelAttributes(): array
    {
        return [
            'id' => $this->id,
            'group_id' => $this->groupId,
            'connection' => $this->connection,
            'container' => $this->container,
            'model' => $this->model,
            'record_id' => $this->recordId,
            'strategy' => $this->strategy,
            'payload' => $this->payload,
            'effective_at' => $this->effectiveAt,
            'executed_at' => $this->executedAt,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'deleted_at' => $this->deletedAt,
        ];
    }

    public function withState(
        ?CarbonImmutable $executedAt,
        ?CarbonImmutable $deletedAt,
        CarbonImmutable $createdAt,
        CarbonImmutable $updatedAt,
    ): self {
        return new self(
            id: $this->id,
            connection: $this->connection,
            container: $this->container,
            model: $this->model,
            recordId: $this->recordId,
            strategy: $this->strategy,
            payload: $this->payload,
            effectiveAt: $this->effectiveAt,
            executedAt: $executedAt,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            deletedAt: $deletedAt,
            groupId: $this->groupId,
        );
    }

    public function isCancelled(): bool
    {
        return $this->deletedAt !== null;
    }

    public function isExecuted(): bool
    {
        return $this->executedAt !== null;
    }

    /**
     * Identity fields whose value differs from the other record.
     *
     * @return list<string>
     */
    public function differingIdentityFields(self $other): array
    {
        $differing = [];

        foreach (self::IDENTITY_FIELDS as $field) {
            if ($this->identityValue($field) !== $other->identityValue($field)) {
                $differing[] = $field;
            }
        }

        return $differing;
    }

    public function hasSameIdentityAs(self $other): bool
    {
        return $this->differingIdentityFields($other) === [];
    }

    /**
     * Semantic equality: same identity and same state.
     */
    public function equals(self $other): bool
    {
        return $this->hasSameIdentityAs($other)
            && self::sameInstant($this->executedAt, $other->executedAt)
            && self::sameInstant($this->deletedAt, $other->deletedAt)
            && self::sameInstant($this->createdAt, $other->createdAt)
            && self::sameInstant($this->updatedAt, $other->updatedAt);
    }

    private function identityValue(string $field): string
    {
        return match ($field) {
            'id' => $this->id,
            'group_id' => 'g:'.($this->groupId ?? "\0"),
            'connection' => $this->connection,
            'container' => $this->container,
            'model' => 'm:'.($this->model ?? "\0"),
            'record_id' => $this->recordId,
            'strategy' => $this->strategy->value,
            'payload' => json_encode(self::canonical($this->payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'effective_at' => self::format($this->effectiveAt),
            default => throw new \LogicException("Unknown identity field [{$field}]."),
        };
    }

    private static function sameInstant(?CarbonImmutable $a, ?CarbonImmutable $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->equalTo($b);
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = array_map(self::canonical(...), $value);

        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }

    /**
     * @param  array<array-key, mixed>|null  $payload
     */
    private static function assertPayload(ErasureStrategy $strategy, ?array $payload): void
    {
        if ($payload !== null) {
            try {
                $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw InvalidErasureRecordException::because('The payload cannot be encoded as JSON.');
            }

            if (strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                throw InvalidErasureRecordException::because('The payload is too large.');
            }
        }

        if ($strategy === ErasureStrategy::Custom) {
            return;
        }

        $payload ??= [];
        $unknown = array_diff(array_keys($payload), $strategy === ErasureStrategy::Redact ? ['key', 'columns'] : ['key']);

        if ($unknown !== []) {
            throw InvalidErasureRecordException::because("The payload of a {$strategy->value} request has unknown keys.");
        }

        if (array_key_exists('key', $payload) && (! is_string($payload['key']) || preg_match(self::IDENTIFIER, $payload['key']) !== 1)) {
            throw InvalidErasureRecordException::because('The payload key must be a valid column name.');
        }

        if ($strategy === ErasureStrategy::Delete) {
            return;
        }

        $columns = $payload['columns'] ?? null;

        if (! is_array($columns) || $columns === [] || array_is_list($columns)) {
            throw InvalidErasureRecordException::because('A redact request needs a non-empty map of columns.');
        }

        foreach ($columns as $column => $value) {
            if (! is_string($column) || preg_match(self::IDENTIFIER, $column) !== 1) {
                throw InvalidErasureRecordException::because('A redacted column name is not valid.');
            }

            if ($value !== null && ! is_scalar($value)) {
                throw InvalidErasureRecordException::because('A redacted value must be a scalar or null.');
            }
        }
    }

    private static function normalize(DateTimeInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->utc()->setMicrosecond(0);
    }

    private static function format(CarbonImmutable $date): string
    {
        return $date->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function string(array $data, string $key): string
    {
        if (! is_string($data[$key])) {
            throw InvalidErasureRecordException::because("The field [{$key}] must be a string.");
        }

        return $data[$key];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function nullableString(array $data, string $key): ?string
    {
        return $data[$key] === null ? null : self::string($data, $key);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function date(array $data, string $key): CarbonImmutable
    {
        $value = self::string($data, $key);

        if (preg_match(self::ISO_DATE, $value) !== 1) {
            throw InvalidErasureRecordException::because("The field [{$key}] is not an ISO-8601 date.");
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            throw InvalidErasureRecordException::because("The field [{$key}] is not a valid date.");
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function nullableDate(array $data, string $key): ?CarbonImmutable
    {
        return $data[$key] === null ? null : self::date($data, $key);
    }
}
