<?php

namespace HeadlessFluentCart\Products;

use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductVariation;
use FluentCart\Framework\Support\Arr;
use HeadlessFluentCart\Money;

/**
 * A product as the outside site shows it. Prices are in the currency's smallest unit, as FluentCart keeps them.
 */
final class ProductView
{
    /**
     * @return array<string, mixed>
     */
    public static function summary(Product $product): array
    {
        $variations = [];
        foreach (self::activeVariants($product) as $variant) {
            $variations[] = self::variation($variant);
        }
        $prices = array_column($variations, 'price');

        return [
            'id'                => (int) $product->ID,
            'slug'              => (string) $product->post_name,
            'name'              => (string) $product->post_title,
            'short_description' => wp_kses_post((string) $product->post_excerpt),
            'permalink'         => (string) get_permalink((int) $product->ID),
            'image'             => (string) $product->thumbnail,
            'currency'          => Money::currency(null),
            'price_range'       => $prices ? ['min' => min($prices), 'max' => max($prices)] : null,
            'in_stock'          => (bool) array_filter(array_column($variations, 'purchasable')),
            'variations'        => $variations,
        ];
    }

    /**
     * The summary plus the full description, every image and the categories.
     *
     * @return array<string, mixed>
     */
    public static function full(Product $product): array
    {
        $categories = [];
        $terms = get_the_terms((int) $product->ID, 'product-categories');
        if (is_array($terms)) {
            foreach ($terms as $term) {
                $categories[] = ['id' => (int) $term->term_id, 'slug' => (string) $term->slug, 'name' => (string) $term->name];
            }
        }

        $images = [];
        foreach ($product->images() as $image) {
            $images[] = [
                'url'          => (string) Arr::get($image, 'url', ''),
                'alt'          => (string) Arr::get($image, 'alt', ''),
                'variation_id' => Arr::get($image, 'variation_id') ? (int) Arr::get($image, 'variation_id') : null,
            ];
        }

        return array_merge(self::summary($product), [
            'description' => wp_kses_post((string) $product->post_content),
            'images'      => $images,
            'categories'  => $categories,
        ]);
    }

    /**
     * The variations a shopper can pick, in the shop's order.
     *
     * @return array<int, mixed>
     */
    private static function activeVariants(Product $product): array
    {
        $variants = [];
        foreach ($product->variants->sortBy('serial_index') as $variant) {
            if ($variant->item_status === 'active') {
                $variants[] = $variant;
            }
        }
        return $variants;
    }

    /**
     * @return array<string, mixed>
     */
    private static function variation(ProductVariation $variant): array
    {
        $otherInfo = (array) $variant->other_info;
        $isSubscription = $variant->payment_type === 'subscription';
        $comparePrice = (int) $variant->compare_price;

        return [
            'id'            => (int) $variant->id,
            'title'         => (string) $variant->variation_title,
            'sku'           => (string) $variant->sku,
            'price'         => (int) $variant->item_price,
            'compare_price' => $comparePrice > 0 ? $comparePrice : null,
            'payment_type'  => (string) $variant->payment_type,
            'stock_status'  => (string) $variant->stock_status,
            'purchasable'   => $variant->canPurchase(1) === true,
            'image'         => $variant->thumbnail ? (string) $variant->thumbnail : null,
            'subscription'  => $isSubscription ? Arr::only($otherInfo, ['repeat_interval', 'trial_days', 'signup_fee', 'times']) : null,
        ];
    }
}
