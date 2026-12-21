<?php
namespace Eccube\Event;
class TemplateEvent {
    private $source; private $parameters = []; private $snippets = [];
    public function __construct($source = '', array $parameters = [], $view = null, $request = null) { $this->source = $source; $this->parameters = $parameters; }
    public function getSource(): string { return $this->source; }
    public function getParameters(): array { return $this->parameters; }
    public function getParameter($key, $default = null) { return array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default; }
    public function hasParameter($key): bool { return array_key_exists($key, $this->parameters); }
    public function setParameter($key, $value) { $this->parameters[$key] = $value; return $this; }
    public function addSnippet($snippet, $include = true) {
        // EC-CUBE 本体と同じく、内部の $snippets（初期値は空）から
        // plugin_snippets を組み直す。他プラグインの登録を消す挙動も再現する。
        $this->snippets[$snippet] = $include;
        $this->setParameter('plugin_snippets', $this->snippets);
        return $this;
    }
}
