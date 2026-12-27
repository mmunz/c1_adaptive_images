<?php
declare(strict_types=1);

namespace C1\AdaptiveImages\ViewHelpers;

use TYPO3Fluid\Fluid\Core\ViewHelper\Exception;

/**
 * Create a adaptive image tag
 *
 * = Examples =
 * @Todo
 * <code title="Default">
 * <ai:image file="EXT:myext/Resources/Public/typo3_logo.png" />
 * </code>
 * <output>
 *
 * </output>
 *
 */
class ImageViewHelper extends AbstractImageBasedViewHelper
{
    /**
     * Sets and initializes $this->imageUtility
     * After that manipulate the data and additionalAttributes arguments.
     *
     * Manipulate the data and additionalAttributes arguments just before the render method
     *
     * @throws \TYPO3\CMS\Extbase\Exception
     * @api
     */
    public function initialize(): void
    {
        parent::initialize();

        $this->imageUtility->setOriginalFile($this->arguments['image']);
        // @extensionScannerIgnoreLine
        $this->imageUtility->init(
            [
                'debug' => $this->arguments['debug'],
                'fileExtension' => $this->arguments['fileExtension'],
                'absolute' => $this->arguments['absolute'],
                'cropVariants' => [
                    $this->arguments['cropVariant'] => [
                        'srcsetWidths' => $this->arguments['srcsetWidths']
                    ]
                ]
            ]
        );
        $this->cropVariants = $this->imageUtility->getCropVariants();

        $this->addAdditionalAttributes();
        $this->addDataAttributes();
    }

    /**
     * @return string
     * @throws Exception
     */
    public function render(): string
    {
        $image = parent::render();

        if ($this->arguments['ratiobox'] === true) {
            $mediaQueries = [
                $this->arguments['cropVariant'] => ''
            ];
            return $this->ratioBoxUtility->wrapInRatioBox($image, $this->arguments['image'], $mediaQueries);
        } else {
            return $image;
        }
    }
}
