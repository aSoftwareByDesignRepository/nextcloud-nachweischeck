<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * nw_otp — partner portal OTP / magic code (hash-only).
 *
 * @method string getEmail()
 * @method void setEmail(string $email)
 * @method string getPurpose()
 * @method void setPurpose(string $purpose)
 * @method string getCodeHash()
 * @method void setCodeHash(string $codeHash)
 * @method ?string getMagicHash()
 * @method void setMagicHash(?string $magicHash)
 * @method int getAttempts()
 * @method void setAttempts(int $attempts)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getExpiresAt()
 * @method void setExpiresAt(\DateTime $expiresAt)
 * @method ?\DateTime getUsedAt()
 * @method void setUsedAt(?\DateTime $usedAt)
 * @method ?string getIpHash()
 * @method void setIpHash(?string $ipHash)
 */
class Otp extends Entity
{
	protected $email;
	protected $purpose;
	protected $codeHash;
	protected $magicHash;
	protected $attempts;
	protected $createdAt;
	protected $expiresAt;
	protected $usedAt;
	protected $ipHash;

	public function __construct()
	{
		$this->addType('attempts', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('expiresAt', 'datetime');
		$this->addType('usedAt', 'datetime');
	}
}
