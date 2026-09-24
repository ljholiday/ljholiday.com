<?php

declare(strict_types=1);

namespace LjHoliday\Framework\View;

use RuntimeException;

final class View
{
    public function __construct(private readonly string $templatePath)
    {
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $path = $this->templatePath . '/' . str_replace('.', '/', $template) . '.php';
        if (!is_file($path)) {
            throw new RuntimeException("Template not found: {$template}");
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $path;

        return (string) ob_get_clean();
    }
}
