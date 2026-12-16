<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

/**
 * The lock of a request could not be obtained in time: another process is
 * working on it. The operation can be retried.
 */
final class ConcurrencyException extends ErasureException {}
