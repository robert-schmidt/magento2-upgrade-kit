<?php
namespace Acme\Catalog\Setup\Patch\Data;

use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\Setup\Patch\DataPatchInterface;

// EAV attributes also use 'backend' => '<class>' and ->getBackend(): none of the cache rules may fire here.
class AddAttribute implements DataPatchInterface
{
    public function __construct(private EavSetupFactory $eavSetupFactory, private Pool $cachePool)
    {
    }

    public function apply()
    {
        $eavSetup = $this->eavSetupFactory->create();
        $eavSetup->addAttribute('catalog_product', 'acme_flags', [
            'type' => 'varchar',
            'backend' => 'Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend',
            'frontend' => '',
            'input' => 'multiselect',
        ]);
        $eavSetup->addAttribute('catalog_product', 'acme_tags', [
            'backend' => \Magento\Eav\Model\Entity\Attribute\Backend\ArrayBackend::class,
            'frontend' => '',
        ]);
        $attribute = $eavSetup->getAttribute('catalog_product', 'acme_flags');
        $table = $attribute->getBackend()->getTable();
        $eavSetup->getEntityType('catalog_product')->getAttribute('sku')->getBackend()->validate(null);
        return $table;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
