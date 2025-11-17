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

			// Scan for thead rows
			$theadRows = [];
			$keyColumnIndices = [];
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if ( !$tableRow->hasChildNodes() ) {
					continue;
				}

				// Expect every single cell to be a <TH>
				$allTh = true;
				$child = $tableRow->firstElementChild;
				while ( $allTh && $child ) {
					$allTh = $child->tagName === 'th';
					$child = $child->nextElementSibling;
				}

				// Extract possible column IDs
				$virtColId = 0;
				$child = $tableRow->firstElementChild;
				while ( $child ) {
					if ( $child->hasAttribute( 'data-is-row-key' ) ) {
						$keyColumnIndices[] = $virtColId;
					}

					$colspan = intval( $child->getAttribute( 'colspan' ) );
					if ( $colspan <= 1 ) {
						$colspan = 1;
					}
					$virtColId += $colspan;

					$child = $child->nextElementSibling;
				}

				if ( !$allTh ) {
					break;
				}

				$theadRows[] = $tableRow;
			}

			// Default to the first column acting as a stable key source
			if ( empty( $keyColumnIndices ) ) {
				$keyColumnIndices = [ 0 ];
			}

			// Check if all requirements are met
			$errorMsg = null;
			// TODO: check if thead is present
			// TODO: check for key overlap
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
					if ( !in_array( $child->getAttribute( 'rowspan' ), [ '', '1' ], true ) ) {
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

			// Compute stable row keys
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if ( !$tableRow->hasChildNodes() ) {
					continue;
				}

				if ( $tableRow->hasAttribute( 'data-row-key' ) ) {
					continue;
				}

				$keyComponents = [];
				$virtColId = 0;
				$child = $tableRow->firstElementChild;
				while ( $child ) {
					// Determine whether this column is a key source, i.e. its position index is listed in
					// $keyColumnIndices. In case of colspan, there are multiple position indices, and we check every
					// single one.
					$isKeySource = false;
					$colspan = intval( $child->getAttribute( 'colspan' ) );
					if ( $colspan <= 1 ) {
						// Micro-optimised path for when there's no colspan involvement
						if ( in_array( $virtColId, $keyColumnIndices, true ) ) {
							$isKeySource = true;
						}
						$virtColId++;
					} else {
						$maxColId = $virtColId + $colspan;
						for ( ; $virtColId < $maxColId; $virtColId++ ) {
							if ( in_array( $virtColId, $keyColumnIndices, true ) ) {
								$isKeySource = true;
								break;
							}
						}
					}

					// Extract as a component
					if ( $isKeySource ) {
						$cellValue = $child->textContent;
						$cellValue = preg_replace( "/\s+/", '', $cellValue );
						$cellValue = mb_strtolower( $cellValue );
						$keyComponents[] = $cellValue;
					}

					$child = $child->nextElementSibling;
				}

				$skey = implode( '; ', $keyComponents );
				$tableRow->setAttribute( 'data-row-key', $skey );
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
