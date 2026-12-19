<?php

declare(strict_types=1);

namespace OCA\NachweisCheck\Tests\Unit\Middleware;

use OCA\NachweisCheck\Exception\ValidationException;
use OCA\NachweisCheck\Middleware\ApiExceptionMiddleware;
use OCP\AppFramework\Controller;
use OCP\IL10N;
use OCP\IRequest;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ApiExceptionMiddlewareTest extends TestCase
{
	public function testExceptionMessagesAndFieldsAreTranslatedWithParamsAtWireBoundary(): void
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getPathInfo')->willReturn('/apps/nachweischeck/api/v1/projects');
		$request->method('getParam')->with('locale')->willReturn('de');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static function (string $text, $params = []): string {
			$map = [
				'Validation failed.' => 'Validierung fehlgeschlagen.',
				'Unmapped work packages: %s' => 'Nicht zugeordnete Arbeitspakete: %s',
			];
			return vsprintf($map[$text] ?? $text, is_array($params) ? $params : [$params]);
		});
		$factory = $this->createMock(IFactory::class);
		$factory->expects($this->once())->method('get')->with('nachweischeck', 'de')->willReturn($l10n);
		$mw = new ApiExceptionMiddleware($request, $factory, $this->createMock(LoggerInterface::class));

		$ex = new ValidationException(
			['work_packages' => 'Unmapped work packages: %s'],
			'Validation failed.',
			['work_packages' => ['AP1, AP2']],
		);
		$res = $mw->afterException($this->createMock(Controller::class), 'x', $ex);
		$data = $res->getData();
		$this->assertSame('Validierung fehlgeschlagen.', $data['message']);
		$this->assertSame('Nicht zugeordnete Arbeitspakete: AP1, AP2', $data['fields']['work_packages']);
	}
}
