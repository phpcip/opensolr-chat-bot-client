<?php

declare(strict_types=1);

namespace Opensolr\ChatBot;

/**
 * A conversation as a file to keep: one page under the Opensolr letterhead, saved as HTML or made into a PDF.
 * The answers come as the widget drew them and are cut down to a short list of tags before they are used.
 */
final class Export
{
    public const BODY_MAX = 4194304;
    private const TURNS_MAX = 100;
    private const QUESTION_MAX = 20000;
    private const ANSWER_MAX = 400000;
    private const NOTE_MAX = 600;
    private const SOURCES_MAX = 30;
    private const PDF_SECONDS = 45;
    private const PDF_BYTES_MAX = 52428800;

    private const TAGLINE = 'MANAGED SOLR · AI SEARCH · WEB CRAWLER';

    /** Kept with their content; any other tag keeps only its text, the DROP ones go whole */
    private const KEEP = ['p', 'br', 'strong', 'b', 'em', 'i', 'del', 's', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'hr', 'div', 'span', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a'];
    private const DROP = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param', 'svg', 'math', 'img', 'picture', 'source', 'video', 'audio', 'track', 'canvas', 'link', 'meta', 'base', 'head', 'title', 'form', 'input', 'button', 'textarea', 'select', 'option', 'template', 'noscript', 'xmp', 'plaintext'];

    /**
     * The conversation of a request body: [turns, page, time], or the reason it cannot be exported.
     *
     * @return array{0: list<array{q: string, a: array{0: string, 1: string}, sources: list<array{title: string, url: string}>, note: string}>, 1: string, 2: string}|string
     */
    public static function read(mixed $data): array|string
    {
        if (!is_array($data) || !is_array($data['turns'] ?? null) || !array_is_list($data['turns'])) {
            return 'The conversation could not be read.';
        }
        if ($data['turns'] === []) {
            return 'There is nothing to export yet.';
        }
        if (count($data['turns']) > self::TURNS_MAX) {
            return 'The conversation is too long to export.';
        }
        $turns = [];
        foreach ($data['turns'] as $t) {
            if (!is_array($t) || !is_string($t['q'] ?? null)) {
                return 'The conversation could not be read.';
            }
            $q = trim(self::text($t['q']));
            $a = is_string($t['a'] ?? null) ? $t['a'] : '';
            if ($q === '' || mb_strlen($q) > self::QUESTION_MAX || strlen($a) > self::ANSWER_MAX) {
                return 'The conversation could not be read.';
            }
            $sources = [];
            $seen = [];
            foreach (is_array($t['sources'] ?? null) ? array_slice($t['sources'], 0, self::SOURCES_MAX) : [] as $s) {
                $url = is_array($s) ? self::url($s['url'] ?? null) : '';
                if ($url === '' || isset($seen[$url])) {
                    continue;
                }
                $seen[$url] = true;
                $title = trim(self::text(is_string($s['title'] ?? null) ? $s['title'] : ''));
                $sources[] = ['title' => mb_substr($title !== '' ? $title : $url, 0, 300), 'url' => $url];
            }
            $turns[] = [
                'q' => $q,
                'a' => self::clean($a),
                'sources' => $sources,
                'note' => mb_substr(trim(self::text(is_string($t['note'] ?? null) ? $t['note'] : '')), 0, self::NOTE_MAX),
            ];
        }
        $time = is_string($data['time'] ?? null) && preg_match('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2}$#', $data['time']) ? $data['time'] : gmdate('m/d/Y H:i:s') . ' UTC';
        return [$turns, self::url($data['page'] ?? null), $time];
    }

    /** Readable text: valid UTF-8, no control characters but line breaks and tabs */
    private static function text(string $s): string
    {
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $s));
    }

    /** An http(s) address with a host, nothing that is not one; the address of a page loses its query and fragment */
    private static function url(mixed $v): string
    {
        $s = is_string($v) ? trim($v) : '';
        if ($s === '' || strlen($s) > 2048 || preg_match('/[\x00-\x20\x7F"<>\\\\]/', $s) || !preg_match('#^https?://#i', $s)) {
            return '';
        }
        $p = parse_url($s);
        return is_array($p) && in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) && ($p['host'] ?? '') !== '' && !isset($p['user']) && !isset($p['pass']) ? $s : '';
    }

    /** The host and path of an address, as it reads under a link */
    private static function shortUrl(string $url): string
    {
        $p = parse_url($url);
        $host = strtolower((string) ($p['host'] ?? ''));
        $path = (string) ($p['path'] ?? '');
        $short = $host . ($path !== '/' ? $path : '');
        return mb_strlen($short) > 120 ? mb_substr($short, 0, 117) . '...' : $short;
    }

    /** A page's own address for the "Exported from" line: scheme, host and path */
    private static function pageUrl(string $url): string
    {
        $p = parse_url($url);
        return strtolower((string) $p['scheme']) . '://' . (string) $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '') . (string) ($p['path'] ?? '/');
    }

    /**
     * The HTML of an answer cut down to the tags the widget draws: links only to http(s) addresses, no attribute but a
     * few known ones, no image, no style but a table cell's alignment. Its first block apart from the rest, so that the
     * page keeps it with the label above it.
     *
     * @return array{0: string, 1: string}
     */
    private static function clean(string $html): array
    {
        if (trim($html) === '') {
            return ['', ''];
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><!DOCTYPE html><html><body><div id="osc-export">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->getElementById('osc-export');
        if ($root === null) {
            return ['', ''];
        }
        self::walk($root);
        $first = '';
        $rest = '';
        foreach (iterator_to_array($root->childNodes) as $n) {
            if ($first === '' && $n instanceof \DOMText && trim($n->textContent) === '') {
                continue;
            }
            if ($first === '') {
                $first = (string) $doc->saveHTML($n);
            } else {
                $rest .= $doc->saveHTML($n);
            }
        }
        return [$first, $rest];
    }

    private static function walk(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $n) {
            if ($n instanceof \DOMText && !($n instanceof \DOMCdataSection)) {
                continue;
            }
            if (!$n instanceof \DOMElement) {
                $node->removeChild($n);
                continue;
            }
            $tag = strtolower($n->localName ?? '');
            if (in_array($tag, self::DROP, true)) {
                $node->removeChild($n);
                continue;
            }
            $href = $tag === 'a' ? self::url($n->getAttribute('href')) : '';
            if (!in_array($tag, self::KEEP, true) || ($tag === 'a' && $href === '')) {
                self::walk($n);
                while ($n->firstChild !== null) {
                    $node->insertBefore($n->firstChild, $n);
                }
                $node->removeChild($n);
                continue;
            }
            $keep = [];
            if ($tag === 'a') {
                $keep = ['href' => $href];
            } elseif ($tag === 'ol') {
                $start = (int) $n->getAttribute('start');
                $keep = $start > 1 && $start < 1000000 ? ['start' => (string) $start] : [];
            } elseif ($tag === 'th' || $tag === 'td') {
                if ($tag === 'th' && in_array($n->getAttribute('scope'), ['col', 'row'], true)) {
                    $keep['scope'] = $n->getAttribute('scope');
                }
                if (preg_match('/^\s*text-align\s*:\s*(left|right|center)\s*;?\s*$/i', $n->getAttribute('style'), $m)) {
                    $keep['style'] = 'text-align:' . strtolower($m[1]);
                }
            } elseif ($tag === 'p') {
                if ($n->getAttribute('class') === 'h') {
                    $keep['class'] = 'h';
                }
                if (preg_match('/^\s*white-space\s*:\s*pre-wrap\s*;?\s*$/i', $n->getAttribute('style'))) {
                    $keep['style'] = 'white-space:pre-wrap';
                }
            } elseif ($tag === 'div' && $n->getAttribute('class') === 'tbl') {
                $keep['class'] = 'tbl';
            }
            foreach (iterator_to_array($n->attributes) as $attr) {
                $n->removeAttributeNode($attr);
            }
            foreach ($keep as $k => $v) {
                $n->setAttribute($k, $v);
            }
            self::walk($n);
        }
    }

    /**
     * The whole page. A PDF gets the fonts of its server; an HTML file gets Space Grotesk from Google Fonts (the system
     * font where it cannot load) and a policy that lets it run nothing and load nothing else.
     *
     * @param list<array{q: string, a: array{0: string, 1: string}, sources: list<array{title: string, url: string}>, note: string}> $turns
     */
    public static function document(string $title, array $turns, string $page, string $time, bool $pdf): string
    {
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = trim($title) !== '' ? trim($title) : 'Chat';
        $logo = self::logo();
        $sources = [];
        foreach ($turns as $t) {
            foreach ($t['sources'] as $s) {
                $sources[$s['url']] = true;
            }
        }
        $out = '<!DOCTYPE html><html lang="en" class="' . ($pdf ? 'pdf' : 'web') . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">';
        if (!$pdf) {
            $out .= '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\' https://fonts.googleapis.com; font-src https://fonts.gstatic.com">'
                . '<meta name="referrer" content="no-referrer">'
                . '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&amp;display=swap">';
        }
        $out .= '<title>' . $h($title) . ' · Chat transcript</title><style>' . self::css() . '</style></head><body><div class="sheet">';

        $out .= '<div class="lh"><table class="lh-t" role="presentation"><tr><td class="lh-b">'
            . '<table class="lh-m" role="presentation"><tr>'
            . ($logo !== '' ? '<td class="lh-i"><img class="lh-logo" src="' . $logo . '" width="44" height="40" alt="Opensolr"></td>' : '')
            . '<td><div class="lh-name">Opensolr</div><div class="lh-tag">' . $h(self::TAGLINE) . '</div></td></tr></table></td>'
            . '<td class="lh-d"><div class="lh-kind">Chat transcript</div><div class="lh-when">' . $h($time) . '</div></td></tr></table></div>';

        $out .= '<div class="cover"><div class="eyebrow">Conversation with</div><h1>' . $h($title) . '</h1>';
        if ($page !== '') {
            $own = self::pageUrl($page);
            $out .= '<p class="from">Exported from <a href="' . $h($own) . '">' . $h(self::shortUrl($own)) . '</a></p>';
        }
        $out .= '<div class="facts-w"><table class="facts" role="presentation"><tr>'
            . '<td><div class="fk">Questions</div><div class="fv">' . count($turns) . '</div></td>'
            . '<td><div class="fk">Sources</div><div class="fv">' . count($sources) . '</div></td>'
            . '<td><div class="fk">Exported</div><div class="fv fv-s">' . $h($time) . '</div></td>'
            . '</tr></table></div></div>';

        $out .= '<div class="turns">';
        foreach ($turns as $i => $t) {
            $out .= '<div class="turn"><div class="num">' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) . '</div>'
                . '<div class="q"><div class="who">You</div><div class="qt" dir="auto">' . $h($t['q']) . '</div></div>'
                . '<div class="a">';
            // Each label stays on the page of what comes first under it
            $label = '<div class="who acc">' . $h($title) . '</div>';
            $note = $t['note'] !== '' ? '<p class="note">' . $h($t['note']) . '</p>' : '';
            if ($t['a'][0] !== '') {
                $out .= '<div class="lead">' . $label . '<div class="md" dir="auto">' . $t['a'][0] . '</div></div>'
                    . ($t['a'][1] !== '' ? '<div class="md md-rest" dir="auto">' . $t['a'][1] . '</div>' : '');
            } else {
                $out .= '<div class="lead">' . $label . $note . '</div>';
                $note = '';
            }
            if ($t['sources'] !== []) {
                $out .= '<div class="src">';
                foreach ($t['sources'] as $n => $s) {
                    $row = '<div class="s"><span class="sn">' . ($n + 1) . '</span><a href="' . $h($s['url']) . '">' . $h($s['title']) . '</a>'
                        . '<div class="su">' . $h(self::shortUrl($s['url'])) . '</div></div>';
                    $out .= $n === 0 ? '<div class="lead"><div class="who">Sources</div>' . $row . '</div>' : $row;
                }
                $out .= '</div>';
            }
            $out .= $note . '</div></div>';
        }
        $out .= '</div>';

        $out .= '<div class="ft"><table role="presentation"><tr><td class="ft-l">'
            . ($logo !== '' ? '<img class="ft-logo" src="' . $logo . '" width="22" height="20" alt="">' : '')
            . '<span>Opensolr</span></td><td class="ft-r"><a href="https://opensolr.com">opensolr.com</a></td></tr></table></div>';

        return $out . '</div></body></html>';
    }

    /** The PDF of a page, or null when it cannot be made here (no renderer, an error, too slow, too large) */
    public static function pdf(string $html, string $binary, string $title): ?string
    {
        if ($binary === '' || !is_file($binary) || !is_executable($binary)) {
            return null;
        }
        $footer = mb_substr(trim(preg_replace('/\s+/u', ' ', $title) ?? ''), 0, 80);
        $cmd = [$binary, '--quiet', '--encoding', 'utf-8', '--disable-javascript', '--disable-local-file-access', '--disable-plugins',
            '--disable-smart-shrinking', '--load-error-handling', 'ignore', '--load-media-error-handling', 'ignore',
            '--page-size', 'A4', '--margin-top', '14mm', '--margin-bottom', '18mm', '--margin-left', '14mm', '--margin-right', '14mm',
            '--footer-font-name', 'Space Grotesk Light', '--footer-font-size', '10', '--footer-spacing', '6',
            '--footer-left', ($footer !== '' ? $footer . '  ·  ' : '') . 'Opensolr', '--footer-right', '[page] / [topage]',
            '--title', $footer !== '' ? $footer : 'Chat transcript', '-', '-'];
        // A UTF-8 locale, or the program reads the title of the page footer as ASCII
        $env = array_merge(getenv(), ['LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8']);
        $p = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($p)) {
            return null;
        }
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $in = $html;
        $out = '';
        $ok = true;
        $deadline = microtime(true) + self::PDF_SECONDS;
        $open = [1 => true, 2 => true];
        while ($open !== []) {
            $left = $deadline - microtime(true);
            if ($left <= 0 || strlen($out) > self::PDF_BYTES_MAX) {
                $ok = false;
                break;
            }
            $read = [];
            foreach (array_keys($open) as $k) {
                $read[] = $pipes[$k];
            }
            $write = $in !== '' ? [$pipes[0]] : null;
            $except = null;
            if (@stream_select($read, $write, $except, (int) $left, (int) (($left - floor($left)) * 1000000)) === false) {
                $ok = false;
                break;
            }
            if ($write) {
                $n = @fwrite($pipes[0], substr($in, 0, 65536));
                if ($n === false) {
                    $ok = false;
                    break;
                }
                $in = (string) substr($in, $n);
                if ($in === '') {
                    fclose($pipes[0]);
                }
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 65536);
                $k = $stream === $pipes[1] ? 1 : 2;
                if ($k === 1 && is_string($chunk)) {
                    $out .= $chunk;
                }
                if (feof($stream)) {
                    fclose($stream);
                    unset($open[$k]);
                }
            }
        }
        if ($in !== '') {
            @fclose($pipes[0]);
        }
        foreach ($open as $k => $_) {
            @fclose($pipes[$k]);
        }
        if (!$ok) {
            proc_terminate($p, 9);
        }
        proc_close($p);
        return $ok && str_starts_with($out, '%PDF') && str_contains(substr($out, -2048), '%%EOF') ? self::plainInfo($out) : null;
    }

    /** The document information of the PDF names Opensolr as its maker; the bytes keep their length, so the file stays valid */
    private static function plainInfo(string $pdf): string
    {
        return (string) preg_replace_callback('#/(Creator|Producer) \(((?:[^()\\\\]|\\\\.)*)\)#s', static function (array $m): string {
            $len = strlen($m[2]);
            $name = 'Opensolr';
            return '/' . $m[1] . ' (' . ($len >= strlen($name) ? str_pad($name, $len) : str_repeat(' ', $len)) . ')';
        }, $pdf);
    }

    /** A file name from the chat's title and the time of the export: letters, digits, spaces and a few marks */
    public static function fileName(string $title, string $time, string $ext): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', $title)), ' .');
        $stamp = trim(strtr(substr($time, 0, 19), '/:', '--'));
        return mb_substr($t !== '' ? $t : 'Chat', 0, 80) . ' ' . $stamp . '.' . $ext;
    }

    private static function logo(): string
    {
        static $uri = null;
        if ($uri === null) {
            $bytes = @file_get_contents(dirname(__DIR__) . '/assets/opensolr-logo.png');
            $uri = is_string($bytes) && str_starts_with($bytes, "\x89PNG") ? 'data:image/png;base64,' . base64_encode($bytes) : '';
        }
        return $uri;
    }

    private static function css(): string
    {
        $sans = "'Space Grotesk','Space Grotesk Light',system-ui,-apple-system,'Segoe UI',Roboto,'Helvetica Neue',Arial,'Noto Sans','Noto Naskh Arabic','Noto Sans Hebrew','Noto Sans Devanagari','Noto Sans Bengali','Noto Sans Tamil','Noto Sans Thai','Noto Sans CJK SC','Noto Sans CJK JP','Noto Sans CJK KR','Noto Sans CJK TC','Noto Sans Georgian','Noto Sans Armenian','Noto Sans Ethiopic','DejaVu Sans','Symbola',sans-serif";
        $mono = "ui-monospace,SFMono-Regular,Menlo,Consolas,'DejaVu Sans Mono','Liberation Mono',monospace";
        return implode('', [
            '*{box-sizing:border-box;-webkit-box-sizing:border-box}',
            'html{-webkit-print-color-adjust:exact;print-color-adjust:exact;-webkit-text-size-adjust:100%}',
            'body{margin:0;font-family:' . $sans . ';font-size:15px;line-height:1.6;color:#1e293b;background:#ffffff}',
            'html.web body{padding:40px 16px 80px;background:#f1f5f9}',
            '.sheet{background:#ffffff}',
            'html.web .sheet{max-width:860px;margin:0 auto;border:1px solid #e2e8f0;border-radius:2px}',
            'table{border-collapse:collapse}',
            'a{color:#c05520}',
            '.lh{background:#0f172a;border-bottom:3px solid #c05520;border-radius:2px 2px 0 0;padding:22px 28px}',
            '.lh-t{width:100%}',
            '.lh-t td{vertical-align:middle}',
            '.lh-i{padding-right:14px;vertical-align:middle}',
            '.lh-logo{display:block;width:44px;height:40px}',
            '.lh-name{font-size:28px;font-weight:700;line-height:1.1;letter-spacing:-0.5px;color:#ffffff}',
            '.lh-tag{margin-top:5px;font-size:14px;font-weight:500;letter-spacing:1px;color:#e2e8f0;white-space:nowrap}',
            '.lh-d{text-align:right;white-space:nowrap}',
            '.lh-kind{font-size:14px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffffff}',
            '.lh-when{margin-top:5px;font-size:14px;font-weight:500;color:#e2e8f0}',
            '.cover{padding:36px 28px 6px}',
            '.eyebrow{font-size:14px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#c05520}',
            'h1{margin:8px 0 10px;font-size:38px;font-weight:700;line-height:1.12;letter-spacing:-1px;color:#0f172a;word-wrap:break-word}',
            '.from{margin:0;font-size:15px;color:#475569;word-wrap:break-word}',
            '.from a{color:#0f172a;font-weight:600;text-decoration:none;border-bottom:1px solid #c05520}',
            '.facts-w{margin:26px -10px 0}',
            '.facts{width:100%;border-collapse:separate;border-spacing:10px 0;table-layout:fixed}',
            '.facts td{width:33.33%;padding:14px 16px;border:1px solid #e2e8f0;border-radius:2px;vertical-align:top}',
            '.fk{font-size:14px;font-weight:600;letter-spacing:1.2px;text-transform:uppercase;color:#64748b}',
            '.fv{margin-top:4px;font-size:30px;font-weight:700;line-height:1.15;color:#0f172a}',
            '.fv-s{font-size:17px;line-height:1.5;padding-top:6px}',
            '.turns{padding:18px 28px 22px}',
            '.turn{position:relative;padding:28px 0 26px 70px;border-top:1px solid #e2e8f0}',
            '.turn:first-child{border-top:2px solid #0f172a}',
            '.num{position:absolute;left:0;top:26px;font-size:32px;font-weight:700;line-height:1;letter-spacing:-1px;color:#c05520}',
            '.who{margin:0 0 6px;font-size:14px;font-weight:700;letter-spacing:1.4px;text-transform:uppercase;color:#64748b;page-break-after:avoid}',
            '.who.acc{color:#c05520}',
            '.q,.lead{page-break-inside:avoid}',
            '.md-rest{margin-top:12px}',
            '.qt{font-size:20px;font-weight:600;line-height:1.45;color:#0f172a;white-space:pre-wrap;word-wrap:break-word}',
            '.a{margin-top:20px;padding:2px 0 2px 20px;border-left:2px solid #c05520}',
            '.md{font-size:15px;line-height:1.7;color:#1e293b;word-wrap:break-word}',
            '.md p,.md ul,.md ol,.md pre,.md blockquote,.md .tbl{margin:0 0 12px}',
            '.md>:last-child{margin-bottom:0}',
            '.md ul,.md ol{padding-left:24px}',
            '.md li{margin:4px 0}',
            '.md li>p{margin:0 0 4px}',
            '.md li>ul,.md li>ol{margin:4px 0 0}',
            '.md .h{margin-top:18px;font-size:18px;line-height:1.4;color:#0f172a}',
            '.md strong,.md b{font-weight:700;color:#0f172a}',
            '.md a{color:#c05520;text-decoration:underline;word-wrap:break-word}',
            '.md code{padding:1px 5px;border:1px solid #e2e8f0;border-radius:2px;background:#f8fafc;color:#0f172a;font-family:' . $mono . ';font-size:14px}',
            '.md pre{padding:14px 16px;border-radius:2px;background:#0f172a;color:#e2e8f0;font-family:' . $mono . ';font-size:14px;line-height:1.6;white-space:pre-wrap;word-wrap:break-word}',
            '.md pre code{padding:0;border:0;background:#0f172a;color:#e2e8f0}',
            '.md blockquote{padding:2px 0 2px 16px;border-left:2px solid #cbd5e1;color:#475569}',
            '.md hr{margin:18px 0;border:0;border-top:1px solid #e2e8f0}',
            '.md del{color:#64748b}',
            '.md table{width:100%;font-size:14px;line-height:1.5}',
            '.md th,.md td{padding:8px 10px;border:1px solid #e2e8f0;text-align:left;vertical-align:top;word-wrap:break-word}',
            '.md th{background:#f1f5f9;font-weight:700;color:#0f172a}',
            '.md thead{display:table-header-group}',
            '.md tr{page-break-inside:avoid}',
            '.md tbody tr:nth-child(even) td{background:#f8fafc}',
            '.src{margin-top:16px;padding-top:14px;border-top:1px solid #e2e8f0}',
            '.s{position:relative;padding:5px 0 7px 34px;page-break-inside:avoid}',
            '.sn{position:absolute;left:0;top:7px;width:22px;height:22px;border:1px solid #cbd5e1;border-radius:2px;font-size:14px;font-weight:600;line-height:20px;text-align:center;color:#475569}',
            '.s a{font-size:15px;font-weight:600;color:#c05520;text-decoration:none;word-wrap:break-word}',
            '.su{font-size:14px;color:#64748b;word-wrap:break-word}',
            '.note{margin:12px 0 0;font-size:14px;font-style:italic;color:#b42318}',
            '.ft{background:#0f172a;border-radius:0 0 2px 2px;padding:16px 28px}',
            '.ft table{width:100%}',
            '.ft td{vertical-align:middle}',
            '.ft-l{font-size:16px;font-weight:700;color:#ffffff;white-space:nowrap}',
            '.ft-logo{width:22px;height:20px;margin-right:10px;vertical-align:middle}',
            '.ft-l span{vertical-align:middle}',
            '.ft-r{text-align:right;font-size:14px;font-weight:600}',
            '.ft-r a{color:#ffffff;text-decoration:none;border-bottom:1px solid #c05520}',
            '@media (max-width:640px){',
            'html.web body{padding:0;background:#ffffff}',
            'html.web .sheet{border:0;border-radius:0}',
            'html.web .lh,html.web .ft{border-radius:0;padding:18px 18px}',
            'html.web .lh-t>tbody>tr>td{display:block;width:auto}',
            'html.web .lh-d{text-align:left;padding-top:14px}',
            'html.web .lh-tag{white-space:normal}',
            'html.web .cover{padding:26px 18px 4px}',
            'html.web h1{font-size:30px}',
            'html.web .facts-w{margin:20px 0 0}',
            'html.web .facts,html.web .facts tbody,html.web .facts tr{display:block;width:100%}',
            'html.web .facts td{display:block;width:auto;margin:0 0 10px}',
            'html.web .turns{padding:12px 18px 18px}',
            'html.web .turn{padding:22px 0 20px}',
            'html.web .num{position:static;margin:0 0 10px;font-size:26px}',
            'html.web .qt{font-size:18px}',
            'html.web .a{padding-left:14px}',
            'html.web .md .tbl{overflow-x:auto}',
            '}',
            '@media print{',
            'html.web body{padding:0;background:#ffffff}',
            'html.web .sheet{max-width:none;border:0}',
            '}',
        ]);
    }
}
