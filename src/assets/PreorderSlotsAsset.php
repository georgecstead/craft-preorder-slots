<?php

namespace georgecstead\preorderslots\assets;

use craft\web\AssetBundle;

class PreorderSlotsAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->css = ['preorder-slots.css'];
        $this->js = ['preorder-slots.js'];
        parent::init();
    }
}
