<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NachweisCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * nw_psess — partner portal session (hash-only token).
 *
 * @method string getTokenHash()
 * @method void setTokenHash(string $tokenHash)
 * @method int getPartnerId()
 * @method void setPartnerId(int $partnerId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method \DateTime getExpiresAt()
 * @method void setExpiresAt(\DateTime $expiresAt)
 * @method \DateTime getAbsExpiresAt()
 * @method void setAbsExpiresAt(\DateTime $absExpiresAt)
 * @method \DateTime getLastSeenAt()
 * @method void setLastSeenAt(\DateTime $lastSeenAt)
 * @method ?string getUaShort()
 * @method void setUaShort(?string $uaShort)
 * @method ?\DateTime getRevokedAt()
 * @method void setRevokedAt(?\DateTime $revokedAt)
 */
class PortalSession extends Entity
{
	protected $tokenHash;
	protected $partnerId;
	protected $createdAt;
	protected $expiresAt;
	protected $absExpiresAt;
	protected $lastSeenAt;
	protected $uaShort;
	protected $revokedAt;

	public function __construct()
	{
		$this->addType('partnerId', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('expiresAt', 'datetime');
		$this->addType('absExpiresAt', 'datetime');
		$this->addType('lastSeenAt', 'datetime');
		$this->addType('revokedAt', 'datetime');
	}
}
