<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\CalDAV\Validation;

use OCA\DAV\CalDAV\Validation\CalDavValidatePlugin;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Test\TestCase;

class CalDavValidatePluginTest extends TestCase {

	private CalDavValidatePlugin $plugin;
	private IAppConfig&MockObject $config;
	private RequestInterface&MockObject $request;
	private ResponseInterface&MockObject $response;

	protected function setUp(): void {
		parent::setUp();
		// construct mock objects
		$this->config = $this->createMock(IAppConfig::class);
		$this->request = $this->createMock(RequestInterface::class);
		$this->response = $this->createMock(ResponseInterface::class);
		$this->plugin = new CalDavValidatePlugin(
			$this->config,
		);
	}

	/** @return resource */
	private function streamFor(string $body) {
		$stream = fopen('php://temp', 'r+');
		fwrite($stream, $body);
		rewind($stream);
		return $stream;
	}

	public function testPutSizeLessThenLimit(): void {

		// construct method responses
		$this->config
			->method('getValueInt')
			->with('dav', 'event_size_limit', 10485760)
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->with('CONTENT_LENGTH')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor("BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:meeting\nEND:VEVENT\nEND:VCALENDAR"));
		// test condition
		$this->assertTrue(
			$this->plugin->beforePut($this->request, $this->response)
		);

	}

	public function testPutSizeMoreThenLimit(): void {

		// construct method responses
		$this->config
			->method('getValueInt')
			->with('dav', 'event_size_limit', 10485760)
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->with('CONTENT_LENGTH')
			->willReturn('16242880');
		$this->expectException(Forbidden::class);
		// test condition
		$this->plugin->beforePut($this->request, $this->response);

	}

	public function testPutSizeMoreThenLimitWithoutContentLength(): void {

		// chunked uploads carry no Content-Length, the actual body size enforces the cap
		$this->config
			->method('getValueInt')
			->willReturn(64);
		$this->request
			->method('getRawServerValue')
			->with('CONTENT_LENGTH')
			->willReturn(null);
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor(str_repeat('a', 128)));
		$this->expectException(Forbidden::class);
		// test condition
		$this->plugin->beforePut($this->request, $this->response);

	}

	public function testPutWithXmlIllegalCharacterIsRejected(): void {

		// construct method responses
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor("BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:A\x10B\nEND:VEVENT\nEND:VCALENDAR"));
		$this->expectException(BadRequest::class);
		// test condition
		$this->plugin->beforePut($this->request, $this->response);

	}

	public function testPutWithJsonEscapedControlCharacterIsRejected(): void {

		// jCal bodies carry forbidden characters as \uXXXX escapes, decoded
		// to the actual bytes only after this validation runs
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor('["summary",{},"text","A\\u0010B"]'));
		$this->expectException(BadRequest::class);
		// test condition
		$this->plugin->beforePut($this->request, $this->response);

	}

	public function testPutWithLiteralBackslashEscapeIsAccepted(): void {

		// `\\u0010` on the wire is an escaped backslash plus literal text —
		// nothing decodes to a control character, so the upload must pass
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor('["description",{},"text","Type \\\\u0010 literally"]'));
		// test condition
		$this->assertTrue(
			$this->plugin->beforePut($this->request, $this->response)
		);

	}

	public function testPutWithEscapedBackslashThenRealEscapeIsRejected(): void {

		// `\\\u0010` = literal backslash followed by a real \u0010 escape
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor('["description",{},"text","A\\\\\\u0010B"]'));
		$this->expectException(BadRequest::class);
		// test condition
		$this->plugin->beforePut($this->request, $this->response);

	}

	public function testPutWithEscapeLikeTextInNativeIcalIsAccepted(): void {

		// `\u` has no meaning in native iCalendar text, the literal string is harmless
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor('BEGIN:VCALENDAR\nBEGIN:VEVENT\nDESCRIPTION:write \\u0010 literally\nEND:VEVENT\nEND:VCALENDAR'));
		// test condition
		$this->assertTrue(
			$this->plugin->beforePut($this->request, $this->response)
		);

	}

	public function testPutIsRejectedWhenRegexScanCannotComplete(): void {

		// a PCRE error (e.g. backtrack limit on pathological backslash runs)
		// must fail closed, not silently pass the body unverified
		$previousLimit = ini_set('pcre.backtrack_limit', '10');
		try {
			$this->config
				->method('getValueInt')
				->willReturn(10485760);
			$this->request
				->method('getRawServerValue')
				->willReturn('1024');
			$this->request
				->method('getBodyAsStream')
				->willReturn($this->streamFor('["description",{},"text","' . str_repeat('\\\\', 500) . '\\u0010"]'));
			$this->expectException(BadRequest::class);
			// test condition
			$this->plugin->beforePut($this->request, $this->response);
		} finally {
			ini_set('pcre.backtrack_limit', (string)$previousLimit);
		}

	}

	public function testPutWithAllowedWhitespaceIsAcceptedAndBodyRestored(): void {

		// tab, LF and CR stay allowed in XML 1.0
		$body = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nSUMMARY:meet\ting\r\nEND:VEVENT\nEND:VCALENDAR";
		// construct method responses
		$this->config
			->method('getValueInt')
			->willReturn(10485760);
		$this->request
			->method('getRawServerValue')
			->willReturn('1024');
		$this->request
			->method('getBodyAsStream')
			->willReturn($this->streamFor($body));
		// the consumed body stream must be handed back to the PUT handler
		$this->request
			->expects($this->once())
			->method('setBody')
			->with($body);
		// test condition
		$this->assertTrue(
			$this->plugin->beforePut($this->request, $this->response)
		);

	}

}
