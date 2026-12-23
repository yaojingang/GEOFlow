<?php

namespace Tests\Unit;

use App\Support\Site\ArticleHtmlPresenter;
use Tests\TestCase;

final class ArticleMarkdownResourceLimitTest extends TestCase
{
    /** GHSA-3jp3-hwvj-8g9p：补全单元格的上限必须作用于整篇文章，而不是每张表各算一次。 */
    public function test_many_small_tables_cannot_expand_into_unbounded_cells(): void
    {
        $columns = 100;
        $table = str_repeat('|a', $columns)."|\n".str_repeat('|-', $columns)."|\n".str_repeat("|b|\n", 100);
        $markdown = implode("\n", array_fill(0, 8, $table));

        $this->assertLessThan(8 * 1024, strlen($markdown));

        $html = ArticleHtmlPresenter::markdownToHtml($markdown);

        $this->assertSame(8, substr_count($html, '<table'));
        $this->assertLessThan(12_000, substr_count($html, '<td'));
    }

    public function test_ordinary_tables_with_missing_cells_still_render_in_full(): void
    {
        $html = ArticleHtmlPresenter::markdownToHtml("|型号|价格|\n|-|-|\n|A1|10|\n|A2|\n");

        $this->assertSame(2, preg_match_all('/<th[ >]/', $html));
        $this->assertSame(4, substr_count($html, '<td'));
        $this->assertStringContainsString('A2', $html);
    }
}
