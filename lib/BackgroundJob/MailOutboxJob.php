<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Outbox drain (FM-08) — every 5 min, 50 mails per run.
 */

namespace OCA\NachweisCheck\BackgroundJob;

use OCA\NachweisCheck\Service\MailOutboxService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

class MailOutboxJob extends TimedJob
{
	public function __construct(ITimeFactory $time, private readonly MailOutboxService $outbox)
	{
		parent::__construct($time);
		$this->setInterval(300);
	}

	protected function run($argument): void
	{
		$this->outbox->drain(50);
	}
}
