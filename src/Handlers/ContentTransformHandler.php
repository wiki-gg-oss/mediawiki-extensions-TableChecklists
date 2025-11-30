<?php

namespace MediaWiki\Extension\TableChecklists\Handlers;

use MediaWiki\Content\Content;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\TableChecklists\OutputTransform\TcpTableTransformStage;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;

class ContentTransformHandler implements
    \MediaWiki\Extension\TableChecklists\Internal\WggContentParserOutputHtmlTransformHook
{
    /**
     * @inheritDoc
     */
    public function onWggContentParserOutputHtmlTransform(
        Content $content,
        Title $title,
        ParserOutput $parserOutput,
        array &$otStages
    ): void {
        if ( !( $content instanceof WikitextContent ) || !$parserOutput->hasText() ) {
            return;
        }

        $text = $parserOutput->getContentHolderText();
		if ( str_contains( $text, '</table>' ) && preg_match( '/class="[^"]*\btrackable\b[^"]*"/', $text ) ) {
            $otStages[] = [
                'class' => TcpTableTransformStage::class,
                'services' => [
                    'TrackingCategories',
                ],
                'args' => [
                    $title,
                ],
            ];
        }
    }
}
