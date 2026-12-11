<?php

declare(strict_types=1);

namespace Opensolr\ChatBot;

use Opensolr\ChatBot\Http\Request;
use Opensolr\ChatBot\Http\Response;

/**
 * The widget script, its public configuration and the captcha check.
 */
final class PublicRoutes
{
    private const CAPTCHA_BODY_MAX = 16384;
    private const REPORT_BODY_MAX = 8192;
    private const EXPORTS_PER_MINUTE = 6;

    public function __construct(private readonly Request $request)
    {
    }

    public function widget(string $name = 'widget.js'): void
    {
        $file = dirname(__DIR__) . '/assets/' . ($name === 'admin.js' ? 'admin.js' : 'widget.js');
        $mtime = is_file($file) ? filemtime($file) : false;
        $size = $mtime !== false ? filesize($file) : false;
        if ($mtime === false || $size === false) {
            Response::json(404, ['error' => 'not_found']);
            return;
        }
        $etag = '"' . dechex($mtime) . '-' . dechex($size) . '"';
        $headers = [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'no-cache',
            'ETag' => $etag,
            // Loaded by <script src> from the owner's pages, also on pages that require CORP (COEP)
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ];
        $match = array_map('trim', explode(',', $this->request->header('If-None-Match')));
        if (in_array($etag, $match, true) || in_array('W/' . $etag, $match, true)) {
            Response::send(304, '', $headers, false);
            return;
        }
        Response::send(200, '', $headers + ['Content-Length' => (string) $size], false);
        if (!$this->request->isHead()) {
            readfile($file);
        }
    }

    public function config(Settings $settings, Logo $logo, bool $accountTools = false, bool $pdf = false): void
    {
        $commands = [];
        foreach (Commands::definitions($settings->int('max_translate_chars'), $accountTools) as $name => [$usage, $description, $example]) {
            $commands[] = ['name' => $name, 'usage' => $usage, 'description' => $description, 'example' => $example];
        }
        $required = $settings->captchaRequired();
        Response::json(200, [
            'title' => $settings->str('title'),
            'launcher_text' => $settings->str('launcher_text'),
            'logo' => $logo->url($this->request->prefix()),
            'accent' => $settings->str('accent'),
            'greeting' => $settings->str('greeting'),
            'placeholder' => $settings->str('placeholder'),
            'max_chars' => $settings->int('max_chars'),
            'max_translate_chars' => $settings->int('max_translate_chars'),
            'questions_per_conversation' => $settings->int('questions_per_conversation'),
            'captcha' => ['required' => $required, 'site_key' => $required ? $settings->str('captcha_site_key') : ''],
            'commands' => $commands,
            'languages' => Languages::all(),
            'export' => ['html' => true, 'pdf' => $pdf],
        ]);
    }

    /**
     * POST /export {format, turns, page, time}: the conversation as an HTML file or a PDF, under the Opensolr letterhead.
     * A few per visitor a minute, one at a time.
     *
     * @param list<string>|null $hosts the allowed domains of a hosted chat, null for a chat on its own site
     */
    public function export(Settings $settings, Limits $limits, ?array $hosts, string $wkhtmltopdf): void
    {
        if (!$this->request->isJson() || !$this->request->originAllowed($hosts)) {
            Response::json(403, ['error' => 'This chat can be exported only from its own site.']);
            return;
        }
        $body = $this->request->body(Export::BODY_MAX);
        if ($body === null) {
            Response::json(413, ['error' => 'The conversation is too long to export.']);
            return;
        }
        $data = json_decode($body, true, 16);
        $format = is_array($data) ? ($data['format'] ?? '') : '';
        if ($format !== 'html' && $format !== 'pdf') {
            Response::json(400, ['error' => 'The conversation could not be read.']);
            return;
        }
        $read = Export::read($data);
        if (is_string($read)) {
            Response::json(400, ['error' => $read]);
            return;
        }
        $key = $limits->key('export', $this->request->clientIp());
        if ($limits->visitorQuestions($key, 60) >= self::EXPORTS_PER_MINUTE) {
            Response::json(429, ['error' => 'Too many exports right now. Please try again in a minute.']);
            return;
        }
        $lock = $limits->acquire($key);
        if ($lock === null) {
            Response::json(429, ['error' => 'An export is already being made. Please wait for it.']);
            return;
        }
        try {
            $limits->register($key, null);
            [$turns, $page, $time] = $read;
            $title = $settings->str('title');
            $pdf = $format === 'pdf';
            $html = Export::document($title, $turns, $page, $time, $pdf);
            if (!$pdf) {
                Response::send(200, $html, self::download('text/html; charset=utf-8', Export::fileName($title, $time, 'html')));
                return;
            }
            @set_time_limit(90);
            $file = Export::pdf($html, $wkhtmltopdf, $title);
            if ($file === null) {
                Response::json(503, ['error' => 'The PDF could not be made right now. Please try again.']);
                return;
            }
            Response::send(200, $file, self::download('application/pdf', Export::fileName($title, $time, 'pdf')));
        } finally {
            $limits->release($key, $lock);
        }
    }

    /** @return array<string, string> */
    private static function download(string $type, string $name): array
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9 ._()-]+/', '_', $name);
        return [
            'Content-Type' => $type,
            'Content-Disposition' => 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'Cache-Control' => 'no-store',
        ];
    }

    /**
     * POST /feedback {turn, rating} and POST /click {turn, url}: the visitor's rating of an answer and a link of an
     * answer opened. Answered 204 whatever happened: nothing for a page to learn.
     */
    public function report(string $route, Journal $journal, ?array $hosts = null): void
    {
        // text/plain too: what a page sends to another site without asking first (sendBeacon, keepalive)
        $readable = $this->request->isJson() || stripos($this->request->header('Content-Type'), 'text/plain') === 0;
        $body = $readable && $this->request->originAllowed($hosts) ? $this->request->body(self::REPORT_BODY_MAX) : null;
        $data = $body !== null ? json_decode($body, true, 4) : null;
        $turn = is_array($data) && is_string($data['turn'] ?? null) ? $data['turn'] : '';
        try {
            if ($route === '/feedback' && is_int($data['rating'] ?? null)) {
                $journal->rate($turn, $data['rating']);
            } elseif ($route === '/click' && is_string($data['url'] ?? null)) {
                $journal->click($turn, $data['url']);
            }
        } catch (\Throwable $e) {
            error_log('Opensolr Chat Bot: a ' . ltrim($route, '/') . ' could not be kept: ' . $e->getMessage());
        }
        Response::send(204, '', ['Cache-Control' => 'no-store'], false);
    }

    public function captcha(Captcha $captcha): void
    {
        if (!$this->request->isJson() || !$this->request->sameOrigin()) {
            Response::json(403, ['ok' => false, 'error' => 'This request is not allowed.']);
            return;
        }
        $body = $this->request->body(self::CAPTCHA_BODY_MAX);
        $data = $body !== null ? json_decode($body, true, 4) : null;
        $token = is_array($data) && is_string($data['token'] ?? null) ? $data['token'] : '';
        if (!preg_match('/^[A-Za-z0-9_-]{20,4000}$/', $token)) {
            Response::json(400, ['ok' => false, 'error' => 'The captcha was not solved. Please try again.']);
            return;
        }
        if (!$captcha->required()) {
            Response::json(200, ['ok' => true]);
            return;
        }
        $error = $captcha->verify($token, $this->request);
        if ($error !== null) {
            Response::json(200, ['ok' => false, 'error' => $error]);
            return;
        }
        $captcha->issuePass($this->request);
        Response::json(200, ['ok' => true]);
    }
}
