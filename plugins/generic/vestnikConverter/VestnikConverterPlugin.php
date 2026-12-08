<?php

namespace APP\plugins\generic\vestnikConverter;

use PKP\plugins\GenericPlugin;

class VestnikConverterPlugin extends GenericPlugin
{
    public function getDisplayName(): string
    {
        return __('plugins.generic.vestnikConverter.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.vestnikConverter.description');
    }
}
