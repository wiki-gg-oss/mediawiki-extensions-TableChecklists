<?php

namespace MediaWiki\Extension\TableChecklists\OutputTransform;

use MediaWiki\OutputTransform\ContentDOMTransformStage;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\Utils\DOMUtils;

class TcpTableTransformStage extends ContentDOMTransformStage {
	public function shouldRun( ParserOutput $po, ?ParserOptions $popts, array $options = [] ): bool {
        $text = $po->getContentHolderText();
		return str_contains( $text, '</table>' ) && preg_match( '/class="[^"]*\btrackable\b[^"]*"/', $text );
	}

	public function transformDOM( Document $dom, ParserOutput $po, ?ParserOptions $popts, array &$options ): Document {
        $hasTcp = false;

        foreach ( $dom->getElementsByTagName( 'table' ) as $tableElement ) {
            if ( !DOMUtils::hasClass( $tableElement, 'trackable' ) ) {
				continue;
            }

			// Require a custom ID on the table
			if ( empty( $tableElement->getAttribute( 'id' ) ) ) {
				continue;
			}

            $hasTcp = true;
            $tableElement->setAttribute( 'data-mw-tcp', true );

			// TODO: implement the rewrite here
        }

        if ( $hasTcp ) {
            $po->addModuleStyles( [ 'ext.tcp.styles' ] );
            $po->addModules( [ 'ext.tcp' ] );
        }

		return $dom;
    }
}
