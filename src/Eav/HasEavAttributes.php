<?php

namespace Laragento\Eav;

/**
 * For models of Magento's entities: queries by the codes of attributes, see Laragento\Eav\Builder.
 *
 * The model has $eavEntityType, the entity_type_code of the table eav_entity_type.
 */
trait HasEavAttributes
{
    public function newEloquentBuilder($query)
    {
        return new Builder($query);
    }

    public function getEavEntityType(): string
    {
        return $this->eavEntityType;
    }

    /** Column that connects the entity with its values. In Adobe Commerce it is row_id for products and categories. */
    public function getEavLinkColumn(): string
    {
        return $this->eavLinkColumn ?? 'entity_id';
    }

    /** Only products and categories have different values for different stores */
    public function hasEavStores(): bool
    {
        return in_array($this->eavEntityType, ['catalog_product', 'catalog_category'], true);
    }
}
