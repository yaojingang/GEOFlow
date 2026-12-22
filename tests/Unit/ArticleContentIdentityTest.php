<?php

namespace Tests\Unit;

use App\Support\GeoFlow\ArticleContentIdentity;
use PHPUnit\Framework\TestCase;

class ArticleContentIdentityTest extends TestCase
{
    public function test_only_whitespace_and_line_ending_differences_are_immaterial(): void
    {
        $base = ['title' => '标题', 'content' => "第一段\n\n第二段", 'excerpt' => null];

        $this->assertTrue(ArticleContentIdentity::same($base, ['title' => ' 标题 ', 'content' => "第一段\r\n\r\n第二段\n"]));
        foreach (['第一段第二段', '第一段 第三段', '第一段。第二段'] as $content) {
            $this->assertFalse(ArticleContentIdentity::same($base, ['title' => '标题', 'content' => $content]), $content);
        }
        $this->assertFalse(ArticleContentIdentity::same(['content' => '10²'], ['content' => '102']));
        $this->assertFalse(ArticleContentIdentity::same(['title' => 'a', 'excerpt' => 'b'], ['title' => 'a', 'keywords' => 'b']));
    }

    public function test_submitted_text_keeps_the_stored_bytes_when_only_line_endings_changed(): void
    {
        $this->assertSame("一\n二\n", ArticleContentIdentity::preserveStored("一\n二\n", "一\r\n二"));
        $this->assertSame("一\n三", ArticleContentIdentity::preserveStored("一\n二", "一\r\n三"));
        $this->assertSame("一\n\n二", ArticleContentIdentity::preserveStored('一 二', "一\r\n\r\n二"));
        $this->assertSame('', ArticleContentIdentity::preserveStored(null, ''));
    }
}
