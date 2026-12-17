<?php

namespace ContentAgent\Security;

use ContentAgent\AgentException;

/**
 * Prüft Texte, die ein Agent schreibt: HTML wird bereinigt, neue MODX-Tags und Bindings werden
 * abgelehnt. Erlaubt sind Links wie [[~12]] und Tags, die im bisherigen Wert schon standen.
 */
class Html
{
    public const MAX_LENGTH = 200000;

    private ?\HTMLPurifier $purifier = null;

    /** HTML aus Rich-Text-Feldern. $old ist der bisherige Wert des Felds. */
    public function rich(string $html, string $old = ''): string
    {
        $this->checkLength($html);
        [$html, $tags] = $this->protectTags($html, $old);
        $html = trim($this->purifier()->purify($html));

        return $tags ? strtr($html, $tags) : $html;
    }

    /** Textfelder: reiner Text bleibt, wie er ist, nur mit HTML wird bereinigt. */
    public function text(string $text, string $old = ''): string
    {
        if ($text === $old) {
            return $text;
        }
        $this->checkBinding($text);
        if (str_contains($text, '<')) {
            return $this->rich($text, $old);
        }
        $this->checkLength($text);
        $this->protectTags($text, $old);

        return $text;
    }

    /** Seitenfelder wie der Titel: kein HTML, keine Tags. */
    public function plain(string $text, string $old = ''): string
    {
        if ($text === $old) {
            return $text;
        }
        $this->checkLength($text);
        $this->protectTags($text, $old);

        return trim(strip_tags($text));
    }

    /** Link: Ressourcen-ID, E-Mail, http(s), tel, relativer Pfad oder Anker. */
    public function link(string $link, string $old = ''): string
    {
        $link = trim($link);
        if ($link === '' || $link === $old) {
            return $link;
        }
        if (preg_match('/^\[\[~(\d+)\]\]$/', $link, $m)) {
            return $m[1];
        }
        $link = preg_replace('/^mailto:/i', '', $link);
        $this->protectTags($link, $old);
        $scheme = preg_match('/^([a-z][a-z0-9+.\-]*):/i', preg_replace('/[\x00-\x20]+/', '', $link), $m) ? strtolower($m[1]) : '';
        if (($scheme !== '' && !in_array($scheme, ['http', 'https', 'tel', 'sms'], true)) || preg_match('/["\'<>\s]/', $link)) {
            throw AgentException::invalid('Ungültiger Link: ' . mb_substr($link, 0, 100));
        }

        return $link;
    }

    /** Werte mit @ am Anfang führt MODX in TVs aus, z. B. @SNIPPET oder @FILE. */
    public function checkBinding(string $value): void
    {
        if (preg_match('/^\s*@(EVAL|SELECT|SNIPPET|CHUNK|FILE|RESOURCE|DOCUMENT|DIRECTORY|INHERIT)\b/i', $value)) {
            throw AgentException::invalid('MODX-Bindings wie @SNIPPET sind in Inhalten nicht erlaubt.');
        }
    }

    /** Ersetzt erlaubte Tags durch Platzhalter, damit HTML Purifier sie nicht verändert. */
    private function protectTags(string $text, string $old): array
    {
        $known = array_flip(self::findTags($old));
        $map = [];
        $key = 'catag' . bin2hex(random_bytes(6));
        foreach (array_unique(self::findTags($text)) as $tag) {
            if (!preg_match('/^\[\[~\d+\]\]$/', $tag) && !isset($known[$tag])) {
                throw AgentException::invalid(
                    'MODX-Tags sind in Inhalten nicht erlaubt: ' . mb_substr($tag, 0, 80)
                    . ' – erlaubt sind Links auf Ressourcen im Format [[~12]].'
                );
            }
            $placeholder = $key . 'x' . count($map) . 'x';
            $map[$placeholder] = $tag;
            $text = str_replace($tag, $placeholder, $text);
        }
        if (str_contains($text, '[[')) {
            throw AgentException::invalid('Unvollständiges MODX-Tag im Inhalt ([[ ohne ]]).');
        }

        return [$text, $map];
    }

    /** Äußere MODX-Tags, verschachtelte zählen zum äußeren. @return string[] */
    public static function findTags(string $text): array
    {
        $tags = [];
        $depth = 0;
        $start = 0;
        for ($i = 0, $n = strlen($text) - 1; $i < $n; $i++) {
            if ($text[$i] === '[' && $text[$i + 1] === '[') {
                if ($depth++ === 0) {
                    $start = $i;
                }
                $i++;
            } elseif ($depth > 0 && $text[$i] === ']' && $text[$i + 1] === ']') {
                if (--$depth === 0) {
                    $tags[] = substr($text, $start, $i + 2 - $start);
                }
                $i++;
            }
        }

        return $tags;
    }

    private function checkLength(string $text): void
    {
        if (strlen($text) > self::MAX_LENGTH) {
            throw AgentException::invalid('Der Text ist zu lang (höchstens ' . self::MAX_LENGTH . ' Byte je Feld).');
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw AgentException::invalid('Der Text ist kein gültiges UTF-8.');
        }
    }

    private function purifier(): \HTMLPurifier
    {
        if ($this->purifier) {
            return $this->purifier;
        }
        if (!class_exists(\HTMLPurifier::class)) {
            require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
        }
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.DefinitionID', 'contentagent');
        $config->set('HTML.DefinitionRev', 1);
        $config->set('Attr.AllowedFrameTargets', ['_blank', '_self']);
        $config->set('HTML.TargetNoreferrer', false);
        $config->set('HTML.TargetNoopener', true);
        $config->set('Attr.EnableID', true);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', '~^https://(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/)~');
        $config->set('Output.Newline', "\n");
        if ($def = $config->maybeGetRawHTMLDefinition()) {
            foreach (['section', 'article', 'aside', 'header', 'footer', 'nav', 'figure'] as $tag) {
                $def->addElement($tag, 'Block', 'Flow', 'Common');
            }
            $def->addElement('figcaption', 'Block', 'Flow', 'Common');
            $def->addElement('mark', 'Inline', 'Inline', 'Common');
            $def->addElement('wbr', 'Inline', 'Empty', 'Core');
            $def->addAttribute('img', 'loading', 'Enum#lazy,eager');
            $def->addAttribute('img', 'srcset', 'Text');
            $def->addAttribute('img', 'sizes', 'Text');
        }

        return $this->purifier = new \HTMLPurifier($config);
    }
}
