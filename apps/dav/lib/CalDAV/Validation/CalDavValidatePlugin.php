<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\CalDAV\Validation;

use OCA\DAV\AppInfo\Application;
use OCP\IAppConfig;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

class CalDavValidatePlugin extends ServerPlugin {

	public function __construct(
		private IAppConfig $config,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$server->on('beforeMethod:PUT', [$this, 'beforePut']);
	}

	public function beforePut(RequestInterface $request, ResponseInterface $response): bool {
		// evaluate if card size exceeds defined limit
		$eventSizeLimit = $this->config->getValueInt(Application::APP_ID, 'event_size_limit', 10485760);
		if ((int)$request->getRawServerValue('CONTENT_LENGTH') > $eventSizeLimit) {
			throw new Forbidden("VEvent or VTodo object exceeds $eventSizeLimit bytes");
		}
		// calendar objects are embedded into XML REPORT responses: characters
		// forbidden by XML 1.0 (C0 controls except tab, LF and CR) would corrupt
		// every response that contains this object, so reject them at PUT time.
		// The read is capped at the size limit so chunked uploads without
		// Content-Length stay bounded as well.
		$body = stream_get_contents($request->getBodyAsStream(), $eventSizeLimit + 1);
		if ($body === false || strlen($body) > $eventSizeLimit) {
			throw new Forbidden("VEvent or VTodo object exceeds $eventSizeLimit bytes");
		}
		// preg_match returns false on PCRE errors — a scan that could not run
		// must not pass, so anything but a clean 0 rejects the object
		if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $body) !== 0) {
			throw new BadRequest('VEvent or VTodo object contains characters that are not allowed in XML 1.0');
		}
		// jCal bodies carry the same characters as \uXXXX escapes; an escape is
		// only real after an even count of consecutive backslashes — `\\u0010` is
		// literal text — and only when the payload is actually JSON, since `\u`
		// has no meaning in native iCalendar text
		$firstChar = substr(ltrim($body), 0, 1);
		if (($firstChar === '[' || $firstChar === '{')
			&& preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\u00(?:0[0-8]|[bBcC]|[eEfF]|1[0-9a-fA-F])/', $body) !== 0) {
			throw new BadRequest('VEvent or VTodo object contains characters that are not allowed in XML 1.0');
		}
		// reading the body consumed the stream, hand it back to the PUT handler
		$request->setBody($body);
		// all tests passed return true
		return true;
	}

}
