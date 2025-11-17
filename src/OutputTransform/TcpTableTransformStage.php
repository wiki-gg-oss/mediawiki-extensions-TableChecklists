<?php

namespace MediaWiki\Extension\TableChecklists\OutputTransform;

use MediaWiki\Message\Message;
use MediaWiki\OutputTransform\ContentDOMTransformStage;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\Utils\DOMUtils;

class TcpTableTransformStage extends ContentDOMTransformStage {
	private function msg( string $msg, ...$params ): Message {
		return wfMessage( $msg, ...$params )
			// TODO: ->page() is required here but not sure if we ever get a reference
			->inContentLanguage();
	}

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
			$tableId = $tableElement->getAttribute( 'id' );
			if ( empty( $tableId ) ) {
				continue;
			}

			// Check if all requirements are met
			$errorMsg = null;
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if ( !$tableRow->hasChildNodes() ) {
					continue;
				}

				// Ensure the first child is a table cell
				if ( !in_array( $tableRow->firstElementChild?->tagName, [ 'th', 'td' ], true ) ) {
					$errorMsg = 'tcp-error-badtablestructure';
					break;
				}

				// Ensure there's no rowspan
				$child = $tableRow->firstElementChild;
				while ( $child ) {
					if ( ( $child->getAttribute( 'rowspan' ) ?? 1 ) !== 1 ) {
						$errorMsg = 'tcp-error-rowspan';
						break;
					}
					$child = $child->nextElementSibling;
				}
			}
			if ( $errorMsg ) {
				$errorElement = $dom->createElement( 'span' );
				$errorElement->setAttribute( 'class', 'error' );
				$errorElement->textContent = $this->msg( 'tcp-error-wrapper', $this->msg( $errorMsg )->plain() )
					->plain();
				$tableElement->before( $errorElement );
				continue;
			}

            $hasTcp = true;
            $tableElement->setAttribute( 'data-mw-tcp', 'root' );

			// Add a new heading cell to the first heading row
			$headingCell = $dom->createElement( 'th' );
			$headingCell->setAttribute( 'class', 'ext-tcp-checklist-header' );
			$headingCell->setAttribute( 'data-mw-tcp', 'header' );
			$headingCellHeight = 0;
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if ( !$tableRow->hasChildNodes() ) {
					continue;
				}

				if ( $tableRow->firstElementChild?->tagName !== 'th' ) {
					break;
				}

				if ( $headingCellHeight === 0 ) {
					$tableRow->prepend( $headingCell );
				}

				$headingCellHeight++;
			}
			$headingCell->setAttribute( 'rowspan', (string)$headingCellHeight );

			// Add a checkbox to each content row to avoid layout shift
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if ( !$tableRow->hasChildNodes() ) {
					continue;
				}

				if ( $tableRow->firstElementChild?->tagName !== 'td' ) {
					continue;
				}

				$checkbox = $dom->createElement( 'input' );
				$checkbox->setAttribute( 'type', 'checkbox' );
				$checkbox->setAttribute( 'disabled', '' );

				$checkboxCell = $dom->createElement( 'td' );
				$checkboxCell->setAttribute( 'data-mw-tcp', 'item' );
				$checkboxCell->appendChild( $checkbox );

				$tableRow->prepend( $checkboxCell );
			}

			// Add a check-all button
			if ( !DOMUtils::hasClass( $tableElement, 'trackable--no-button' ) ) {
				$checkAllButton = $dom->createElement( 'button' );
				$checkAllButton->setAttribute( 'type', 'button' );
				$checkAllButton->setAttribute( 'disabled', '' );
				$checkAllButton->setAttribute( 'data-mw-tcp', 'checkAll' );
				$checkAllButton->setAttribute( 'data-mw-tcp-for', $tableId );
				$checkAllButton->textContent = $this->msg( 'tcp-checkallbutton' )->plain();
				$tableElement->before( $checkAllButton );
			}
        }

        if ( $hasTcp ) {
            $po->addModuleStyles( [ 'ext.tcp.styles' ] );
            $po->addModules( [ 'ext.tcp' ] );
        }

		return $dom;
    }
}
