<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laragento\Eav\HasEavAttributes;
use Laragento\Media\Gallery;
use Laragento\Relations\HasFull;
use Laragento\Relations\HasProductParts;

/**
 * Class CatalogProductEntity
 * 
 * @property int $entity_id
 * @property int $attribute_set_id
 * @property string $type_id
 * @property string|null $sku
 * @property int $has_options
 * @property int $required_options
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * 
 * @property Gallery $gallery
 * @property \Illuminate\Support\Collection $variants, $configurations, $prices, $stock, $related, $upsell, $crosssell
 * @property Collection|CatalogCategoryProduct[] $catalog_category_products
 * @property Collection|CatalogCompareItem[] $catalog_compare_items
 * @property Collection|CatalogProductBundleOption[] $catalog_product_bundle_options
 * @property Collection|CatalogProductBundlePriceIndex[] $catalog_product_bundle_price_indices
 * @property Collection|CatalogProductBundleSelection[] $catalog_product_bundle_selections
 * @property Collection|CatalogProductEntityDatetime[] $catalog_product_entity_datetimes
 * @property Collection|CatalogProductEntityDecimal[] $catalog_product_entity_decimals
 * @property Collection|CatalogProductEntityGallery[] $catalog_product_entity_galleries
 * @property Collection|CatalogProductEntityInt[] $catalog_product_entity_ints
 * @property Collection|CatalogProductEntityMediaGalleryValue[] $catalog_product_entity_media_gallery_values
 * @property Collection|CatalogProductEntityMediaGalleryValueToEntity[] $catalog_product_entity_media_gallery_value_to_entities
 * @property Collection|CatalogProductEntityText[] $catalog_product_entity_texts
 * @property Collection|CatalogProductEntityTierPrice[] $catalog_product_entity_tier_prices
 * @property Collection|CatalogProductEntityVarchar[] $catalog_product_entity_varchars
 * @property Collection|CatalogProductFrontendAction[] $catalog_product_frontend_actions
 * @property Collection|CatalogProductIndexTierPrice[] $catalog_product_index_tier_prices
 * @property Collection|CatalogProductLink[] $catalog_product_links
 * @property Collection|CatalogProductOption[] $catalog_product_options
 * @property Collection|CatalogProductRelation[] $catalog_product_relations
 * @property Collection|CatalogProductSuperAttribute[] $catalog_product_super_attributes
 * @property Collection|CatalogProductSuperLink[] $catalog_product_super_links
 * @property Collection|CatalogProductWebsite[] $catalog_product_websites
 * @property Collection|CatalogUrlRewriteProductCategory[] $catalog_url_rewrite_product_category
 * @property Collection|CataloginventoryStockItem[] $cataloginventory_stock_items
 * @property Collection|DownloadableLink[] $downloadable_links
 * @property Collection|DownloadableSample[] $downloadable_samples
 * @property Collection|ProductAlertPrice[] $product_alert_prices
 * @property Collection|ProductAlertStock[] $product_alert_stocks
 * @property Collection|ReportComparedProductIndex[] $report_compared_product_indices
 * @property Collection|ReportViewedProductAggregatedDaily[] $report_viewed_product_aggregated_dailies
 * @property Collection|ReportViewedProductAggregatedMonthly[] $report_viewed_product_aggregated_monthlies
 * @property Collection|ReportViewedProductAggregatedYearly[] $report_viewed_product_aggregated_yearlies
 * @property Collection|ReportViewedProductIndex[] $report_viewed_product_indices
 * @property Collection|WeeeTax[] $weee_taxes
 * @property Collection|WishlistItem[] $wishlist_items
 * @property Collection|UrlRewrite[] $url_rewrites
 * @property Collection|CatalogProductLink[] $product_links
 * @property Collection|CatalogProductRelation[] $parent_relations
 * @property Collection|CatalogProductSuperLink[] $configurable_links
 * @property Collection|CatalogProductWebsite[] $websites
 * @property Collection|CataloginventoryStockItem[] $stock_items
 * @property Collection|CatalogProductOption[] $options
 * @property Collection|CatalogProductEntityTierPrice[] $tier_prices
 * @property Collection|CatalogCategoryEntity[] $categories
 *
 * @package Laragento\Models
 */
class CatalogProductEntity extends Model
{
	use HasEavAttributes, HasProductParts, HasFull;

	/** What full() loads */
	protected array $full = ['gallery', 'configurations', 'prices', 'stock', 'related', 'upsell', 'crosssell'];

	protected $eavEntityType = 'catalog_product';
	protected $table = 'catalog_product_entity';
	protected $primaryKey = 'entity_id';

	protected $casts = [
		'attribute_set_id' => 'int',
		'has_options' => 'int',
		'required_options' => 'int'
	];

	protected $fillable = [
		'attribute_set_id',
		'type_id',
		'sku',
		'has_options',
		'required_options'
	];

	public function catalog_category_products()
	{
		return $this->hasMany(CatalogCategoryProduct::class, 'product_id');
	}

	public function catalog_compare_items()
	{
		return $this->hasMany(CatalogCompareItem::class, 'product_id');
	}

	public function catalog_product_bundle_options()
	{
		return $this->hasMany(CatalogProductBundleOption::class, 'parent_id');
	}

	public function catalog_product_bundle_price_indices()
	{
		return $this->hasMany(CatalogProductBundlePriceIndex::class, 'entity_id');
	}

	public function catalog_product_bundle_selections()
	{
		return $this->hasMany(CatalogProductBundleSelection::class, 'product_id');
	}

	public function catalog_product_entity_datetimes()
	{
		return $this->hasMany(CatalogProductEntityDatetime::class, 'entity_id');
	}

	public function catalog_product_entity_decimals()
	{
		return $this->hasMany(CatalogProductEntityDecimal::class, 'entity_id');
	}

	public function catalog_product_entity_galleries()
	{
		return $this->hasMany(CatalogProductEntityGallery::class, 'entity_id');
	}

	public function catalog_product_entity_ints()
	{
		return $this->hasMany(CatalogProductEntityInt::class, 'entity_id');
	}

	public function catalog_product_entity_media_gallery_values()
	{
		return $this->hasMany(CatalogProductEntityMediaGalleryValue::class, 'entity_id');
	}

	public function catalog_product_entity_media_gallery_value_to_entities()
	{
		return $this->hasMany(CatalogProductEntityMediaGalleryValueToEntity::class, 'entity_id');
	}

	public function catalog_product_entity_texts()
	{
		return $this->hasMany(CatalogProductEntityText::class, 'entity_id');
	}

	public function catalog_product_entity_tier_prices()
	{
		return $this->hasMany(CatalogProductEntityTierPrice::class, 'entity_id');
	}

	public function catalog_product_entity_varchars()
	{
		return $this->hasMany(CatalogProductEntityVarchar::class, 'entity_id');
	}
	
	public function url_rewrites()
	{
		// categories and pages have the same IDs in this table
		return $this->hasMany(UrlRewrite::class, 'entity_id')->where('entity_type', 'product');
	}

	public function catalog_product_frontend_actions()
	{
		return $this->hasMany(CatalogProductFrontendAction::class, 'product_id');
	}

	public function catalog_product_index_tier_prices()
	{
		return $this->hasMany(CatalogProductIndexTierPrice::class, 'entity_id');
	}

	public function catalog_product_links()
	{
		return $this->hasMany(CatalogProductLink::class, 'linked_product_id');
	}

	public function catalog_product_options()
	{
		return $this->hasMany(CatalogProductOption::class, 'product_id');
	}

	public function catalog_product_relations()
	{
		return $this->hasMany(CatalogProductRelation::class, 'parent_id');
	}

	public function catalog_product_super_attributes()
	{
		return $this->hasMany(CatalogProductSuperAttribute::class, 'product_id');
	}

	public function catalog_product_super_links()
	{
		return $this->hasMany(CatalogProductSuperLink::class, 'product_id');
	}

	public function catalog_product_websites()
	{
		return $this->hasMany(CatalogProductWebsite::class, 'product_id');
	}

	public function catalog_url_rewrite_product_category()
	{
		return $this->hasMany(CatalogUrlRewriteProductCategory::class, 'product_id');
	}

	public function cataloginventory_stock_items()
	{
		return $this->hasMany(CataloginventoryStockItem::class, 'product_id');
	}

	public function downloadable_links()
	{
		return $this->hasMany(DownloadableLink::class, 'product_id');
	}

	public function downloadable_samples()
	{
		return $this->hasMany(DownloadableSample::class, 'product_id');
	}

	public function product_alert_prices()
	{
		return $this->hasMany(ProductAlertPrice::class, 'product_id');
	}

	public function product_alert_stocks()
	{
		return $this->hasMany(ProductAlertStock::class, 'product_id');
	}

	public function report_compared_product_indices()
	{
		return $this->hasMany(ReportComparedProductIndex::class, 'product_id');
	}

	public function report_viewed_product_aggregated_dailies()
	{
		return $this->hasMany(ReportViewedProductAggregatedDaily::class, 'product_id');
	}

	public function report_viewed_product_aggregated_monthlies()
	{
		return $this->hasMany(ReportViewedProductAggregatedMonthly::class, 'product_id');
	}

	public function report_viewed_product_aggregated_yearlies()
	{
		return $this->hasMany(ReportViewedProductAggregatedYearly::class, 'product_id');
	}

	public function report_viewed_product_indices()
	{
		return $this->hasMany(ReportViewedProductIndex::class, 'product_id');
	}

	public function weee_taxes()
	{
		return $this->hasMany(WeeeTax::class, 'entity_id');
	}

	public function wishlist_items()
	{
		return $this->hasMany(WishlistItem::class, 'product_id');
	}

	public function product_links()
	{
		return $this->hasMany(CatalogProductLink::class, 'product_id');
	}

	public function parent_relations()
	{
		return $this->hasMany(CatalogProductRelation::class, 'child_id');
	}

	public function configurable_links()
	{
		return $this->hasMany(CatalogProductSuperLink::class, 'parent_id');
	}

	/** Short name of catalog_product_websites */
	public function websites()
	{
		return $this->hasMany(CatalogProductWebsite::class, 'product_id');
	}

	/** Short name of cataloginventory_stock_items */
	public function stock_items()
	{
		return $this->hasMany(CataloginventoryStockItem::class, 'product_id');
	}

	/** Short name of catalog_product_options */
	public function options()
	{
		return $this->hasMany(CatalogProductOption::class, 'product_id');
	}

	/** Short name of catalog_product_entity_tier_prices */
	public function tier_prices()
	{
		return $this->hasMany(CatalogProductEntityTierPrice::class, 'entity_id');
	}

	public function categories()
	{
		return $this->belongsToMany(CatalogCategoryEntity::class, 'catalog_category_product', 'product_id', 'category_id')->withPivot('position');
	}
}
