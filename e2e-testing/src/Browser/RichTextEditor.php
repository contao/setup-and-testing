<?php

declare(strict_types=1);

/*
 * This file is part of Contao.
 *
 * (c) Leo Feyer
 *
 * @license LGPL-3.0-or-later
 */

namespace Contao\E2eTesting\Browser;

use Playwright\Locator\LocatorInterface;
use Playwright\Page\PageInterface;

final readonly class RichTextEditor
{
    public function __construct(
        private PageInterface $page,
        private LocatorInterface $body,
        private string|null $id = null,
    ) {
    }

    public function body(): LocatorInterface
    {
        return $this->body;
    }

    public function waitForInitialization(): void
    {
        if (null !== $this->id) {
            $this->page->waitForFunction('id => !!(window.hugerte ?? window.tinymce)?.get(id)?.initialized', $this->id);
        }

        $this->body->locator(':scope:read-write')->waitFor();
    }

    public function waitForFocus(): void
    {
        $this->body->locator(':scope:read-write:focus')->waitFor();
    }

    public function focus(): void
    {
        if (null === $this->id) {
            $this->activate();

            return;
        }

        $this->waitForInitialization();
        $this->page->evaluate('id => { (window.hugerte ?? window.tinymce).get(id).focus() }', $this->id);
        $this->waitForFocus();
    }

    public function moveCaretToStart(): void
    {
        $this->select(true);
    }

    public function moveCaretToEnd(): void
    {
        $this->select(false);
    }

    public function selectAll(): void
    {
        $this->select(null);
    }

    public function type(string $text): void
    {
        $this->waitForFocus();
        $this->page->keyboard()->type($text);
    }

    private function activate(): void
    {
        $this->body->click();
        $this->waitForFocus();
    }

    private function select(bool|null $start): void
    {
        $this->waitForFocus();
        $this->body->evaluate(<<<'JS'
            (body, start) => {
                const editor = (window.parent.hugerte ?? window.parent.tinymce).activeEditor;
                if (editor?.getBody() !== body) throw new Error('Rich text editor lost focus');
                editor.selection.select(body, true);
                if (start !== null) editor.selection.collapse(start);
            }
            JS, $start);
    }
}
