<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Queued outbound mail (FM-08, copy-adapted from kanzleicheck). Recipient
 * ICrypto-encrypted at rest + sha256 to_hash for lookups; idem_key UNIQUE
 * makes every enqueue replay-safe.
 *
 * @method string getIdemKey()
 * @method void setIdemKey(string $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method int|null getProjectId()
 * @method void setProjectId(int|null $v)
 * @method string getToHash()
 * @method void setToHash(string $v)
 * @method string|null getToEnc()
 * @method void setToEnc(string|null $v)
 * @method string getLocale()
 * @method void setLocale(string $v)
 * @method string|null getParamsJson()
 * @method void setParamsJson(string|null $v)
 * @method bool getDiscard()
 * @method void setDiscard(bool $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method int getTries()
 * @method void setTries(int $v)
 * @method \DateTime getNextTryAt()
 * @method void setNextTryAt(\DateTime $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 * @method \DateTime|null getSentAt()
 * @method void setSentAt(\DateTime|null $v)
 */
class MailOutbox extends Entity
{
	protected string $idemKey = '';
	protected string $kind = '';
	protected ?int $projectId = null;
	protected string $toHash = '';
	protected ?string $toEnc = null;
	protected string $locale = 'de';
	protected ?string $paramsJson = null;
	protected bool $discard = false;
	protected string $state = 'pending';
	protected int $tries = 0;
	protected ?\DateTime $nextTryAt = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $sentAt = null;

	public function __construct()
	{
		$this->addType('idemKey', 'string');
		$this->addType('kind', 'string');
		$this->addType('projectId', 'integer');
		$this->addType('toHash', 'string');
		$this->addType('toEnc', 'string');
		$this->addType('locale', 'string');
		$this->addType('paramsJson', 'string');
		$this->addType('discard', 'boolean');
		$this->addType('state', 'string');
		$this->addType('tries', 'integer');
		$this->addType('nextTryAt', 'datetime');
		$this->addType('createdAt', 'datetime');
		$this->addType('sentAt', 'datetime');
	}
}
