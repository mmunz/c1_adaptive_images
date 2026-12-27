<?php
declare(strict_types=1);

namespace C1\AdaptiveImages\ViewHelpers;

use C1\AdaptiveImages\Utility\ImageUtility;
use C1\AdaptiveImages\Utility\Placeholder\ImagePlaceholderUtility;
use C1\AdaptiveImages\Utility\RatioBoxUtility;
use InvalidArgumentException;
use RuntimeException;
use TYPO3\CMS\Core\Imaging\ImageManipulation\CropVariantCollection;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Resource\Exception\ResourceDoesNotExistException;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Service\ImageService;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractTagBasedViewHelper;
use TYPO3Fluid\Fluid\Core\ViewHelper\Exception;
use TYPO3Fluid\Fluid\Core\ViewHelper\TagBuilder;
use UnexpectedValueException;

abstract class AbstractImageBasedViewHelper extends AbstractTagBasedViewHelper
{
    protected array $cropVariants;

    /**
     * @var bool
     */
    protected $escapeOutput = false;

    /**
     * @var string
     */
    protected $tagName = 'img';

    public function __construct(
        protected readonly ImageUtility $imageUtility,
        protected readonly RatioBoxUtility $ratioBoxUtility,
        protected readonly ImagePlaceholderUtility $imagePlaceholderUtility,
        protected readonly ImageService $imageService
    ) {
        // not calling parent constructor on purpose because TYPO3\CMS\Fluid\ViewHelpers\ImageViewHelper sets the
        // imageService there with makeInstance which made the unit tests fail. Instead we just set imageService here.
        $this->setTagBuilder(new TagBuilder($this->tagName));
    }

    public function initializeArguments(): void
    {
        parent::initializeArguments();

        $this->registerArgument('alt', 'string', 'Specifies an alternate text for an image', false);
        $this->registerArgument('ismap', 'string', 'Specifies an image as a server-side image-map. Rarely used. Look at usemap instead', false);
        $this->registerArgument('longdesc', 'string', 'Specifies the URL to a document that contains a long description of an image', false);
        $this->registerArgument('usemap', 'string', 'Specifies an image as a client-side image-map', false);
        $this->registerArgument('loading', 'string', 'Native lazy-loading for images property. Can be "lazy", "eager" or "auto"', false);
        $this->registerArgument('decoding', 'string', 'Provides an image decoding hint to the browser. Can be "sync", "async" or "auto"', false);

        $this->registerArgument('src', 'string', 'a path to a file, a combined FAL identifier or an uid (int). If $treatIdAsReference is set, the integer is considered the uid of the sys_file_reference record. If you already got a FAL object, consider using the $image parameter instead', false, '');
        $this->registerArgument('treatIdAsReference', 'bool', 'given src argument is a sys_file_reference record', false, false);
        $this->registerArgument('image', 'object', 'a FAL object (\\TYPO3\\CMS\\Core\\Resource\\File or \\TYPO3\\CMS\\Core\\Resource\\FileReference)');
        $this->registerArgument('crop', 'string|bool', 'overrule cropping of image (setting to FALSE disables the cropping set in FileReference)');
        $this->registerArgument('cropVariant', 'string', 'select a cropping variant, in case multiple croppings have been specified or stored in FileReference', false, 'default');
        $this->registerArgument('fileExtension', 'string', 'Custom file extension to use');

        $this->registerArgument('width', 'string', 'width of the image. This can be a numeric value representing the fixed width of the image in pixels. But you can also perform simple calculations by adding "m" or "c" to the value. See imgResource.width for possible options.');
        $this->registerArgument('height', 'string', 'height of the image. This can be a numeric value representing the fixed height of the image in pixels. But you can also perform simple calculations by adding "m" or "c" to the value. See imgResource.width for possible options.');
        $this->registerArgument('minWidth', 'int', 'minimum width of the image');
        $this->registerArgument('minHeight', 'int', 'minimum height of the image');
        $this->registerArgument('maxWidth', 'int', 'maximum width of the image');
        $this->registerArgument('maxHeight', 'int', 'maximum height of the image');
        $this->registerArgument('absolute', 'bool', 'Force absolute URL', false, false);

        $this->registerArgument(
            'lazy',
            'bool',
            'lazy load images with lazyload.js',
            false,
            false
        );
        $this->registerArgument(
            'debug',
            'bool',
            'Use IM/GM to write image infos on the srcset candidates',
            false,
            false
        );
        $this->registerArgument(
            'jsdebug',
            'bool',
            'Add debug information about the current image using javascript.',
            false,
            false
        );
        $this->registerArgument(
            'srcsetWidths',
            'string',
            'comma seperated list of integers containing the widths of srcset candidates to create for the img tag',
            false,
            '360,768,1024,1920'
        );
        $this->registerArgument(
            'sizes',
            'string',
            'sizes attribute for the img tag. Takes precedence over additionalAttributes["sizes"] if both are given. Default: 100vw',
            false
        );
        $this->registerArgument(
            'placeholderInline',
            'boolean',
            'Include placeholder inline in HTML (base64 encoded)',
            false,
            true
        );
        $this->registerArgument('placeholderWidth', 'integer', 'Width of the placeholder image', false, 100);
        $this->registerArgument(
            'ratiobox',
            'bool',
            'The image is wrapped in a ratio box if true.',
            false,
            false
        );
    }

    public function initialize(): void
    {
        parent::initialize();
        $this->checkImageArguments();
        $this->resolveImage();
        // Apply declared tag attributes to the tag (replaces registerTagAttribute() removed in Fluid v5)
        foreach (['alt', 'ismap', 'longdesc', 'usemap', 'loading', 'decoding'] as $attr) {
            if ($this->hasArgument($attr) && $this->arguments[$attr] !== null) {
                $this->tag->addAttribute($attr, $this->arguments[$attr]);
            }
        }
    }

    /**
     * @throws Exception
     */
    protected function checkImageArguments(): void
    {
        $src = (string)$this->arguments['src'];
        if (($src === '' && $this->arguments['image'] === null) || ($src !== '' && $this->arguments['image'] !== null)) {
            throw new Exception('You must either specify a string src or a File object.', 1382284106);
        }

        if ((string)$this->arguments['fileExtension'] && !GeneralUtility::inList($GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'], (string)$this->arguments['fileExtension'])) {
            throw new Exception('The extension ' . $this->arguments['fileExtension'] . ' is not specified in $GLOBALS[\'TYPO3_CONF_VARS\'][\'GFX\'][\'imagefile_ext\'] as a valid image file extension and can not be processed.', 1618989190);
        }
    }

    /**
     * Replace the arguments src and image with the resolved FAL object, so that everything that needs the image
     * (srcset candidates, placeholder, ratio box) works for both arguments.
     *
     * @throws Exception
     */
    protected function resolveImage(): void
    {
        try {
            $this->arguments['image'] = $this->imageService->getImage(
                (string)$this->arguments['src'],
                $this->arguments['image'],
                (bool)$this->arguments['treatIdAsReference']
            );
            $this->arguments['src'] = '';
        } catch (ResourceDoesNotExistException $e) {
            // thrown if file does not exist
            throw new Exception($e->getMessage(), 1509741911, $e);
        } catch (UnexpectedValueException $e) {
            // thrown if a file has been replaced with a folder
            throw new Exception($e->getMessage(), 1509741912, $e);
        } catch (RuntimeException $e) {
            // RuntimeException thrown if a file is outside of a storage
            throw new Exception($e->getMessage(), 1509741913, $e);
        } catch (InvalidArgumentException $e) {
            // thrown if file storage does not exist
            throw new Exception($e->getMessage(), 1509741914, $e);
        }
    }

    /** isLazyLoading
     * @return bool
     */
    public function isLazyLoading()
    {
        if ($this->hasArgument('lazy')) {
            return $this->arguments['lazy'] === true;
        } else {
            return false;
        }
    }
    /**
     * getPlaceHolder
     * @param string $cropVariant
     * @return string
     */
    public function getPlaceholder(string $cropVariant)
    {
        $placeholder = $this->imagePlaceholderUtility->getPlaceholderImage(
            $this->arguments['image'],
            $this->arguments['placeholderInline'],
            $cropVariant,
            (int) $this->arguments['placeholderWidth'],
            $this->arguments['absolute'] ?? false
        );
        return $placeholder . ' ' . $this->arguments['placeholderWidth'] . 'w';
    }

    /**
     * addDataAttributes
     *
     * merge our own data-attributes with the ones coming from the viewhelper arguments (if any). The latter takes
     * precedence, i.e.: It is possible to overwrite any default data-attributes used here from the viewHelper's
     * attributes if necessary.
     *
     * @return void
     */
    public function addDataAttributes()
    {
        $data = [];

        if ($this->isLazyLoading()) {
            $data['sizes'] = 'auto';
            $data['srcset'] = $this->getSrcSetString();
        }

        if ($this->hasArgument('data') && is_array($this->arguments['data'])) {
            $data = array_merge($data, $this->arguments['data']);
        }
        if ($this->hasArgument('jsdebug')) {
            $jsdebug = $this->arguments['jsdebug'];
            if ($jsdebug === true || $jsdebug === 'true' || $jsdebug === 1 || $jsdebug === '1') {
                $data['img-debug'] = 1;
                GeneralUtility::makeInstance(AssetCollector::class)->addJavaScript(
                    'c1_adaptive_images_debugimgsizes',
                    'EXT:c1_adaptive_images/Resources/Public/JavaScript/debugimgsizes.js'
                );
            }
        }
        $this->arguments['data'] = $data;
        foreach ($data as $dataAttributeKey => $dataAttributeValue) {
            $this->tag->addAttribute('data-' . $dataAttributeKey, $dataAttributeValue);
        }
    }

    /**
     * addAdditionalAttributes
     *
     * merge our own additionalAttributes with the ones coming from the viewhelper arguments (if any). The latter takes
     * precedence, i.e.: It is possible to overwrite any default param from the viewHelper if necessary.
     *
     * @return void
     */
    public function addAdditionalAttributes()
    {
        $additionalAttributes = null;

        $extraAdditionalAttributes = [
            'sizes' => '100vw',
        ];

        if ($this->isLazyLoading()) {
            $extraAdditionalAttributes['srcset'] = $this->getPlaceholder($this->arguments['cropVariant']);
        } else {
            $extraAdditionalAttributes['srcset'] = $this->getSrcSetString();
        }

        if ($this->hasArgument('additionalAttributes') && is_array($this->arguments['additionalAttributes'])) {
            $additionalAttributes = array_merge($extraAdditionalAttributes, $this->arguments['additionalAttributes']);
        } else {
            $additionalAttributes = $extraAdditionalAttributes;
        }

        // argument sizes overwrites $additionalAttributes['sizes'] if it is given
        if ($this->hasArgument('sizes')) {
            $additionalAttributes['sizes'] = $this->arguments['sizes'];
        }

        $this->tag->addAttributes($additionalAttributes);
        $this->arguments['additionalAttributes'] = $additionalAttributes;
    }

    /** getSrcSetString
     * @return string
     */
    public function getSrcSetString()
    {
        return $this->imageUtility->getSrcSetString($this->cropVariants[$this->arguments['cropVariant']]['candidates']);
    }

    /**
     * Resizes a given image (if required) and renders the respective img tag
     *
     * @see https://docs.typo3.org/typo3cms/TyposcriptReference/ContentObjects/Image/
     *
     * @throws Exception
     * @return string Rendered tag
     */
    public function render(): string
    {
        $this->checkImageArguments();

        try {
            $image = $this->imageService->getImage((string)$this->arguments['src'], $this->arguments['image'], (bool)$this->arguments['treatIdAsReference']);
            $cropString = $this->arguments['crop'];
            if ($cropString === null && $image->hasProperty('crop') && $image->getProperty('crop')) {
                $cropString = $image->getProperty('crop');
            }
            $cropVariantCollection = CropVariantCollection::create((string)$cropString);
            $cropVariant = $this->arguments['cropVariant'] ?: 'default';
            $cropArea = $cropVariantCollection->getCropArea($cropVariant);
            $processingInstructions = [
                'width' => $this->arguments['width'],
                'height' => $this->arguments['height'],
                'minWidth' => $this->arguments['minWidth'],
                'minHeight' => $this->arguments['minHeight'],
                'maxWidth' => $this->arguments['maxWidth'],
                'maxHeight' => $this->arguments['maxHeight'],
                'crop' => $cropArea->isEmpty() ? null : $cropArea->makeAbsoluteBasedOnFile($image),
            ];
            if (!empty($this->arguments['fileExtension'] ?? '')) {
                $processingInstructions['fileExtension'] = $this->arguments['fileExtension'];
            }
            $processedImage = $this->imageService->applyProcessingInstructions($image, $processingInstructions);
            $imageUri = $this->imageService->getImageUri($processedImage, $this->arguments['absolute']);

            if (!$this->tag->hasAttribute('data-focus-area')) {
                $focusArea = $cropVariantCollection->getFocusArea($cropVariant);
                if (!$focusArea->isEmpty()) {
                    $this->tag->addAttribute(
                        'data-focus-area',
                        (string)json_encode($focusArea->makeAbsoluteBasedOnFile($image)->asArray())
                    );
                }
            }
            $this->tag->addAttribute('src', $imageUri);
            $this->tag->addAttribute('width', $processedImage->getProperty('width'));
            $this->tag->addAttribute('height', $processedImage->getProperty('height'));

            // The alt-attribute is mandatory to have valid html-code, therefore add it even if it is empty.
            // Cast: the property can be null, and Fluid 5's TagBuilder omits attributes with a null value.
            if (empty($this->arguments['alt'])) {
                $this->tag->addAttribute('alt', (string)($image->hasProperty('alternative') ? $image->getProperty('alternative') : ''));
            }
            // Add title-attribute from property if not already set and the property is not an empty string
            $title = (string)($image->hasProperty('title') ? $image->getProperty('title') : '');
            if (empty($this->additionalArguments['title']) && $title !== '') {
                $this->tag->addAttribute('title', $title);
            }
        } catch (ResourceDoesNotExistException $e) {
            // thrown if file does not exist
            throw new Exception($e->getMessage(), 1509741911, $e);
        } catch (UnexpectedValueException $e) {
            // thrown if a file has been replaced with a folder
            throw new Exception($e->getMessage(), 1509741912, $e);
        } catch (RuntimeException $e) {
            // RuntimeException thrown if a file is outside of a storage
            throw new Exception($e->getMessage(), 1509741913, $e);
        } catch (InvalidArgumentException $e) {
            // thrown if file storage does not exist
            throw new Exception($e->getMessage(), 1509741914, $e);
        }
        return $this->tag->render();
    }
}
