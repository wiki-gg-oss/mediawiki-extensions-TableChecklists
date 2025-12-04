<?php

namespace MediaWiki\Extension\TableChecklists\Handlers;

use MediaWiki\Config\Config;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Content\Content;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\TableChecklists\OutputTransform\TcpTableTransformStage;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use ParserFactory;
use Wikimedia\ObjectFactory\ObjectFactory;
use Wikimedia\Parsoid\Utils\ContentUtils;
use Wikimedia\Parsoid\Utils\DOMCompat;
use Wikimedia\Parsoid\Utils\DOMUtils;

class ContentTransformHandler implements
    \MediaWiki\Content\Hook\ContentAlterParserOutputHook,
    \MediaWiki\Extension\TableChecklists\Internal\WggContentParserOutputHtmlTransformHook
{
    public function __construct(
        private readonly Config $config,
        private readonly ObjectFactory $objectFactory,
        private readonly ParserFactory $parserFactory
    ) { }

    private function getStageSpec( Title $title ): array {
        return [
            'class' => TcpTableTransformStage::class,
            'services' => [
                'TrackingCategories',
            ],
            'args' => [
                $title,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function onWggContentParserOutputHtmlTransform(
        Content $content,
        Title $title,
        ParserOutput $po,
        array &$otStages
    ): void {
        if ( !( $content instanceof WikitextContent ) || !$po->hasText() ) {
            return;
        }

        $text = $po->getContentHolderText();
		if ( str_contains( $text, '</table>' ) && preg_match( '/class="[^"]*\btrackable\b[^"]*"/', $text ) ) {
            $otStages[] = $this->getStageSpec( $title );
        }
    }

    /**
     * @inheritDoc
     */
	public function onContentAlterParserOutput( $content, $title, $po ) {
        // Skip this hook if the optimised route for stacking TCP & BigTable is available
        if ( defined( ContentHandler::class . '::WGG_HAS_OPTIMISED_DOM_TRANSFORM_PATH' ) ) {
            return;
        }

        $otStages = [];
        $this->onWggContentParserOutputHtmlTransform( $content, $title, $po, $otStages );

        if ( !empty( $otStages ) ) {
			$otLogger = LoggerFactory::getInstance( 'TcpContentTransformHook' );
            $parserOptions = $this->parserFactory->getInstance()->getOptions();
			$otStageOpts = [];

			$doc = DOMUtils::parseHTML( $po->getContentHolderText() );

			foreach ( $otStages as $otStageSpec ) {
				$otClass = $otStageSpec['class'];
				$otSvcOptions = new ServiceOptions( $otClass::CONSTRUCTOR_OPTIONS, $this->config );
				$ot = $this->objectFactory->createObject(
					$otStageSpec,
					[
						'assertClass' => \MediaWiki\OutputTransform\ContentDOMTransformStage::class,
						'extraArgs' => [ $otSvcOptions, $otLogger ],
					]
				);

				$ot->transformDOM( $doc, $po, $parserOptions, $otStageOpts );
			}

			$body = DOMCompat::getBody( $doc );
			$po->setContentHolderText( ContentUtils::toXML( $body, [ 'innerXML' => true ] ) );
        }
    }
}
