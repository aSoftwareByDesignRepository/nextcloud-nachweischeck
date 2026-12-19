<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Exception;

class ValidationException extends NwException
{
	/**
	 * @param array<string, string> $fields field => message msgid
	 * @param array<string, list<string|int|float>> $fieldParams field => msgid parameters
	 * @param list<string|int|float> $messageParams message msgid parameters
	 */
	public function __construct(array $fields, string $message = 'Validation failed.', array $fieldParams = [], array $messageParams = [])
	{
		parent::__construct('VALIDATION_FAILED', $message, 400, $fields, $messageParams, $fieldParams);
	}
}
