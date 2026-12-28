<?php
declare(strict_types=1);

namespace C1\AdaptiveImages\Tests\Unit\ViewHelpers;

use C1\AdaptiveImages\Service\SettingsService;
use C1\AdaptiveImages\Utility\CropVariantUtility;
use C1\AdaptiveImages\Utility\DebugUtility;
use C1\AdaptiveImages\Utility\ImageUtility;
use C1\AdaptiveImages\Utility\MathUtility;
use C1\AdaptiveImages\Utility\Placeholder\ImagePlaceholderUtility;
use C1\AdaptiveImages\Utility\RatioBoxUtility;
use C1\AdaptiveImages\ViewHelpers\GetSrcsetViewHelper;
use C1\AdaptiveImages\ViewHelpers\ImageViewHelper;
use C1\AdaptiveImages\ViewHelpers\PictureViewHelper;
use C1\AdaptiveImages\ViewHelpers\RatioBoxViewHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Service\ImageService;
use TYPO3Fluid\Fluid\Core\Rendering\RenderingContext;
use TYPO3Fluid\Fluid\Core\ViewHelper\ViewHelperInterface;

/**
 * Renders the ViewHelpers with an image of 800x600 pixels, only the image processing is mocked
 */
class RenderingTest extends AbstractViewHelperTestCase
{
    private const DEFAULT_SRCSET = 'srcset="/image@360.jpg 360w,/image@768.jpg 768w,/image@800.jpg 800w"';

    private FileInterface $file;
    private ImageService $imageService;
    private CropVariantUtility $cropVariantUtility;
    private RatioBoxUtility $ratioBoxUtility;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['processor_allowUpscaling'] = false;
        $GLOBALS['TYPO3_CONF_VARS']['GFX']['imagefile_ext'] = 'jpg,webp';

        $this->file = $this->mockFileObject(['width' => 800, 'height' => 600]);
        $this->cropVariantUtility = new CropVariantUtility(new MathUtility());
        $this->ratioBoxUtility = new RatioBoxUtility($this->createMock(PageRenderer::class), $this->cropVariantUtility);

        $this->imageService = $this->createMock(ImageService::class);
        $this->imageService
            ->method('getImage')
            ->willReturnCallback(fn (string $src, $image) => $image ?? $this->file);
        $this->imageService
            ->method('applyProcessingInstructions')
            ->willReturnCallback(fn ($file, array $instructions) => $this->mockProcessedFileObject([
                'width' => min(800, (int)($instructions['width'] ?? 0) ?: 800),
                'height' => 600,
                'extension' => $instructions['fileExtension'] ?? 'jpg',
            ]));
        $this->imageService
            ->method('getImageUri')
            ->willReturnCallback(fn ($file, bool $absolute = false) => sprintf(
                '%s/image@%d.%s',
                $absolute ? 'http://domain.tld' : '',
                $file->getProperty('width'),
                $file->getProperty('extension')
            ));
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']);
        parent::tearDown();
    }

    private function render(ViewHelperInterface $viewHelper, array $arguments): string
    {
        foreach ($viewHelper->prepareArguments() as $name => $definition) {
            $arguments += [$name => $definition->getDefaultValue()];
        }
        $viewHelper->setRenderingContext(new RenderingContext());
        $viewHelper->setArguments($arguments);
        $viewHelper->setRenderChildrenClosure(fn () => 'children');
        return $viewHelper->initializeArgumentsAndRender();
    }

    /**
     * @param class-string<ImageViewHelper|PictureViewHelper> $className
     */
    private function renderImage(string $className, array $arguments): string
    {
        $settingsService = $this->createMock(SettingsService::class);
        $settingsService->method('getSettings')->willReturn([]);
        $imageUtility = new ImageUtility(
            $settingsService,
            $this->imageService,
            $this->cropVariantUtility,
            new DebugUtility(),
            new MathUtility()
        );
        return $this->render(
            new $className(
                $imageUtility,
                $this->ratioBoxUtility,
                new ImagePlaceholderUtility($this->imageService, $this->cropVariantUtility),
                $this->imageService
            ),
            $arguments
        );
    }

    public static function imageViewHelpersProvider(): array
    {
        return [
            'ai:image' => [ImageViewHelper::class],
            'ai:picture' => [PictureViewHelper::class],
        ];
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function rendersWithImageArgumentOnly(string $className): void
    {
        $result = $this->renderImage($className, ['image' => $this->file]);
        self::assertStringContainsString(self::DEFAULT_SRCSET, $result);
        self::assertStringContainsString('sizes="100vw"', $result);
        self::assertStringNotContainsString('<source', $result);
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function rendersWithSrcArgument(string $className): void
    {
        self::assertStringContainsString(
            self::DEFAULT_SRCSET,
            $this->renderImage($className, ['src' => '1:/image.jpg', 'ratiobox' => true])
        );
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function srcsetRespectsFileExtensionAndAbsolute(string $className): void
    {
        self::assertStringContainsString(
            'srcset="http://domain.tld/image@320.webp 320w"',
            $this->renderImage($className, [
                'image' => $this->file,
                'srcsetWidths' => '320',
                'fileExtension' => 'webp',
                'absolute' => true,
            ])
        );
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function sizesFromAdditionalAttributesIsUsedWhenArgumentIsMissing(string $className): void
    {
        self::assertStringContainsString(
            'sizes="50vw"',
            $this->renderImage($className, [
                'image' => $this->file,
                'additionalAttributes' => ['sizes' => '50vw'],
            ])
        );
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function sizesArgumentTakesPrecedenceOverAdditionalAttributes(string $className): void
    {
        self::assertStringContainsString(
            'sizes="33vw"',
            $this->renderImage($className, [
                'image' => $this->file,
                'sizes' => '33vw',
                'additionalAttributes' => ['sizes' => '50vw'],
            ])
        );
    }

    #[Test]
    #[DataProvider('imageViewHelpersProvider')]
    public function debugScriptIsOnlyIncludedWithJsdebug(string $className): void
    {
        $assetCollector = new AssetCollector();
        GeneralUtility::setSingletonInstance(AssetCollector::class, $assetCollector);

        self::assertStringNotContainsString(
            'data-img-debug',
            $this->renderImage($className, ['image' => $this->file, 'jsdebug' => false])
        );
        self::assertSame([], $assetCollector->getJavaScripts());

        self::assertStringContainsString(
            'data-img-debug="1"',
            $this->renderImage($className, ['image' => $this->file, 'jsdebug' => true])
        );
        self::assertCount(1, $assetCollector->getJavaScripts());

        GeneralUtility::purgeInstances();
    }

    #[Test]
    public function pictureRendersSourceWithoutMedia(): void
    {
        self::assertStringContainsString(
            '<source srcset="/image@320.jpg 320w" sizes="100vw"',
            $this->renderImage(PictureViewHelper::class, [
                'image' => $this->file,
                'sources' => ['mobile' => ['srcsetWidths' => '320']],
            ])
        );
    }

    #[Test]
    public function ratioBoxRendersWithoutMediaQueries(): void
    {
        self::assertSame(
            '<div class="rb rb--75">children</div>',
            $this->render(new RatioBoxViewHelper($this->ratioBoxUtility), ['file' => $this->file])
        );
    }

    #[Test]
    public function getSrcsetUsesRealWidthsAndListsThemOnce(): void
    {
        self::assertSame(
            '/image@320.jpg 320w,/image@640.jpg 640w,/image@800.jpg 800w',
            $this->render(
                new GetSrcsetViewHelper($this->imageService, new MathUtility(), new DebugUtility()),
                ['file' => $this->file]
            )
        );
    }

    #[Test]
    public function getSrcsetUsesRequestedWidthsIfTheRealWidthIsUnknown(): void
    {
        $imageService = $this->createMock(ImageService::class);
        $imageService->method('applyProcessingInstructions')->willReturn(
            $this->mockProcessedFileObject(['width' => null, 'height' => null])
        );
        $imageService->method('getImageUri')->willReturn('/image.jpg');

        self::assertSame(
            '/image.jpg 320w,/image.jpg 640w',
            $this->render(
                new GetSrcsetViewHelper($imageService, new MathUtility(), new DebugUtility()),
                ['file' => $this->file, 'widths' => '320,640']
            )
        );
    }
}
