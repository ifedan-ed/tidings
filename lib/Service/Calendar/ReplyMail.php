<?php

declare(strict_types=1);

namespace OCA\Tidings\Service\Calendar;

/**
 * The iMIP message (RFC 6047) that carries a REPLY: a short text part and
 * the text/calendar part with method=REPLY, as multipart/alternative.
 *
 * Built here as a complete RFC 5322 message because JMAP cannot set the
 * "method" parameter of a body part; the browser imports it with
 * Email/import and submits it from the account the invitation reached.
 */
final class ReplyMail {
	public static function build(string $fromName, string $fromEmail, string $toName, string $toEmail, string $subject, string $text, string $ics, \DateTimeImmutable $now, string $domain): string {
		$boundary = 'tidings-' . bin2hex(random_bytes(12));
		$crlf = "\r\n";
		$headers = [
			'From: ' . self::address($fromName, $fromEmail),
			'To: ' . self::address($toName, $toEmail),
			'Subject: ' . self::encode($subject),
			'Date: ' . $now->format(\DateTimeInterface::RFC2822),
			'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
			'MIME-Version: 1.0',
			'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
		];
		$body = [
			'--' . $boundary,
			'Content-Type: text/plain; charset=utf-8',
			'Content-Transfer-Encoding: base64',
			'',
			rtrim(chunk_split(base64_encode($text), 76, $crlf)),
			'--' . $boundary,
			'Content-Type: text/calendar; charset=utf-8; method=REPLY',
			'Content-Transfer-Encoding: base64',
			'',
			rtrim(chunk_split(base64_encode($ics), 76, $crlf)),
			'--' . $boundary . '--',
			'',
		];
		return implode($crlf, $headers) . $crlf . $crlf . implode($crlf, $body);
	}

	private static function address(string $name, string $email): string {
		$name = trim($name);
		return $name === '' ? $email : self::encode($name) . ' <' . $email . '>';
	}

	/** RFC 2047 for anything that is not plain printable ASCII. */
	private static function encode(string $value): string {
		$value = str_replace(["\r", "\n"], ' ', $value);
		if (preg_match('/^[\x20-\x7e]*$/', $value) && !preg_match('/[",<>()@;:\\\\]/', $value)) {
			return $value;
		}
		return '=?UTF-8?B?' . base64_encode($value) . '?=';
	}
}
