<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class SshConsoleFrontendTest extends TestCase
{
    public function test_browser_terminal_sends_initial_and_dynamic_dimensions_with_typed_input(): void
    {
        $view = file_get_contents(dirname(__DIR__, 2).'/resources/views/virtual-machines/show.blade.php');

        $this->assertIsString($view);
        $this->assertStringContainsString('xterm@5.3.0', $view);
        $this->assertStringContainsString('rows: String(term.rows)', $view);
        $this->assertStringContainsString('cols: String(term.cols)', $view);
        $this->assertStringContainsString('terminal.onResize(({ cols, rows })', $view);
        $this->assertStringContainsString("type: 'resize', cols, rows", $view);
        $this->assertStringContainsString("type: 'input', data", $view);
        $this->assertStringContainsString('new ResizeObserver(fitTerminal)', $view);
    }
}
