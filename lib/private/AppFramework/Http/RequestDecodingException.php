<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\AppFramework\Http;

use OCP\AppFramework\Http;

/**
 * Thrown when the request body could not be decoded as declared, e.g.
 * malformed JSON or a body announced by Content-Length that never arrived.
 */
class RequestDecodingException extends \Exception {
	public function __construct(
		string $message,
		private readonly int $httpStatus = Http::STATUS_BAD_REQUEST,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}
}
