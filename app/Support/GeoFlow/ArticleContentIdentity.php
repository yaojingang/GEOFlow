<?php

namespace App\Support\GeoFlow;

use App\Models\Article;

/**
 * 全站统一的“正文是否发生实质变化”口径。
 *
 * 只有空白和换行风格的差异不会改变质检事实，因此不应让质检结果、人工审核或人工放行失效。
 * 全半角、上标等兼容字符可能改变数值含义（例如 10² 与 102），仍按实质变化处理。
 */
final class ArticleContentIdentity
{
    public const FIELDS = ['title', 'excerpt', 'content', 'keywords', 'meta_description'];

    /** @param array<string,mixed>|Article $content */
    public static function hash(array|Article $content): string
    {
        $normalized = array_map(self::normalize(...), self::fields($content));

        return hash('sha256', json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * 只看标题和正文。禁止发布的结论针对文章的表述，改关键词、摘要或描述不算改写。
     *
     * @param  array<string,mixed>|Article  $content
     */
    public static function bodyHash(array|Article $content): string
    {
        return self::hash(array_replace(self::fields($content), ['excerpt' => '', 'keywords' => '', 'meta_description' => '']));
    }

    /**
     * @param  array<string,mixed>|Article  $left
     * @param  array<string,mixed>|Article  $right
     */
    public static function same(array|Article $left, array|Article $right): bool
    {
        return hash_equals(self::hash($left), self::hash($right));
    }

    public static function normalize(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', $value);

        return $collapsed === null ? $value : trim($collapsed);
    }

    /**
     * 浏览器表单会把换行统一提交为 CRLF。仅换行风格或首尾空白不同时沿用已保存的原文，
     * 避免“打开后直接保存”被识别为一次编辑。
     */
    public static function preserveStored(?string $stored, string $submitted): string
    {
        $canonical = static fn (string $value): string => str_replace(["\r\n", "\r"], "\n", $value);

        return trim($canonical((string) $stored)) === trim($canonical($submitted))
            ? (string) $stored
            : $canonical($submitted);
    }

    /**
     * @param  array<string,mixed>|Article  $content
     * @return array<string,string>
     */
    public static function fields(array|Article $content): array
    {
        $fields = [];
        foreach (self::FIELDS as $field) {
            $value = $content instanceof Article ? $content->getAttribute($field) : ($content[$field] ?? '');
            $fields[$field] = is_scalar($value) ? (string) $value : '';
        }

        return $fields;
    }
}
