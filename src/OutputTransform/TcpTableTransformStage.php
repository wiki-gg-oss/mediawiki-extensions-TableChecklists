<?php

namespace MediaWiki\Extension\TableChecklists\OutputTransform;

use DOMElement;
use MediaWiki\Category\TrackingCategories;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Message\Message;
use MediaWiki\OutputTransform\ContentDOMTransformStage;
use MediaWiki\Page\PageReference;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use Psr\Log\LoggerInterface;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\Utils\DOMUtils;

class TcpTableTransformStage extends ContentDOMTransformStage {

	public function __construct(
		ServiceOptions $options,
		LoggerInterface $logger,
		private readonly TrackingCategories $trackingCategories,
		private readonly PageReference $page
	) {
		parent::__construct( $options, $logger );
	}

	private function msg( string $msg, ...$params ): Message {
		return wfMessage( $msg, ...$params )
			->page( $this->page )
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
				$this->error( $po, $dom, $tableElement, 'tcp-error-noid' );
				continue;
			}

			if ( $this->transformTable( $dom, $tableElement, $po ) ) {
				$hasTcp = true;
			}
		}

        if ( $hasTcp ) {
            $po->addModuleStyles( [ 'ext.tcp.styles' ] );
            $po->addModules( [ 'ext.tcp' ] );
        }

		return $dom;
	}

	private function transformTable( Document $dom, DOMElement $tableElement, ParserOutput $po ): bool {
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
		// WE'RE NOT ACTUALLY DONE SELECTING POTENTIAL KEY COLUMNS, but it's better we do some sanity checks before
		// continuing.

		// Check if the thead exists
		if ( empty( $theadRows ) ) {
			return $this->error( $po, $dom, $tableElement, 'tcp-error-nothead' );
		}

		// Check if all row-level requirements are met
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
				if ( $child->tagName === 'td' ) {
					if ( !in_array( $child->getAttribute( 'rowspan' ), [ '', '1' ], true ) ) {
						$errorMsg = 'tcp-error-rowspan';
						break;
					}
				}
				$child = $child->nextElementSibling;
			}
		}
		if ( $errorMsg ) {
			return $this->error( $po, $dom, $tableElement, $errorMsg );
		}

		// If we haven't found explicit key component columns, let's determine them on our own
		if ( empty( $keyColumnIndices ) ) {
			$keyColumnIndices = [ 0 ];

			// Scan first few rows to determine if the first column is a sufficient potential key or not. Think, rows
			// starting with an image cell (game DLCs or boss icon) then a name cell.
			//
			// Essentially, what we do here is take the first N columns, with N initially defined as 1 and incrementing
			// whenever an empty cell is found. We ignore colspan in this scan for simplicity.
			$rowCounter = 0;
			$rowLimit = 5;
			$maxCellIndex = 2;
			foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
				if (
					!$tableRow->hasChildNodes()
					|| $tableRow->firstElementChild->tagName !== 'td'
					|| $tableRow->hasAttribute( 'data-row-key' )
				) {
					continue;
				}

				$child = $tableRow->firstElementChild;
				$childIndex = 0;
				while ( $child && $childIndex++ < $maxCellIndex ) {
					$colspan = intval( $child->getAttribute( 'colspan' ) );
					if ( $colspan >= 2 ) {
						break;
					}

					if ( !empty( trim( $child->textContent ) ) ) {
						if ( !in_array( $childIndex - 1, $keyColumnIndices, true ) ) {
							$keyColumnIndices[] = $childIndex - 1;
						}
						break;
					}
					$child = $child->nextElementSibling;
				}

				if ( ++$rowCounter >= $rowLimit ) {
					break;
				}
			}
		}

		// Compute stable row keys
		foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
			if ( 
				!$tableRow->hasChildNodes()
				|| $tableRow->firstElementChild->tagName !== 'td'
				|| $tableRow->hasAttribute( 'data-row-key' )
			) {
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
					// TODO: really need to (1) ignore <style>, <script>, <noscript> (2) use alt for images
					$cellValue = preg_replace( "/\s+/", '', $cellValue );
					$cellValue = mb_strtolower( $cellValue );
					$cellValue = mb_substr( $cellValue, 0, 70 );
					$keyComponents[] = $cellValue;
				}

				$child = $child->nextElementSibling;
			}

			$skey = implode( '; ', $keyComponents );
			$tableRow->setAttribute( 'data-row-key', $skey );
		}

		// Confirm all keys are unique
		$uniqueKeyMap = [];
		foreach ( $tableElement->getElementsByTagName( 'tr' ) as $tableRow ) {
			if ( $tableRow->hasAttribute( 'data-row-key' ) ) {
				$rowKey = $tableRow->getAttribute( 'data-row-key' );
				if ( array_key_exists( $rowKey, $uniqueKeyMap ) ) {
					return $this->error( $po, $dom, $tableElement, 'tcp-error-nonuniquekeys' );
				}
				$uniqueKeyMap[$rowKey] = true;
			}
		}
		unset( $uniqueKeyMap );

        $tableElement->setAttribute( 'data-mw-tcp', 'root' );

		// Add a new heading cell to the first heading row
		$headingCell = $dom->createElement( 'th' );
		$headingCell->setAttribute( 'class', 'ext-tcp-checklist-header' );
		$headingCell->setAttribute( 'data-mw-tcp', 'header' );
		foreach ( $theadRows as $tableRow ) {
			if ( $tableRow->hasChildNodes() ) {
				$tableRow->prepend( $headingCell );
				break;
			}
		}
		$headingCell->setAttribute( 'rowspan', (string)count( $theadRows ) );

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
		/*if ( !DOMUtils::hasClass( $tableElement, 'trackable--no-button' ) ) {
			$checkAllButton = $dom->createElement( 'button' );
			$checkAllButton->setAttribute( 'type', 'button' );
			$checkAllButton->setAttribute( 'disabled', '' );
			$checkAllButton->setAttribute( 'data-mw-tcp', 'checkAll' );
			$checkAllButton->setAttribute( 'data-mw-tcp-for', $tableId );
			$checkAllButton->textContent = $this->msg( 'tcp-checkallbutton' )->plain();
			$tableElement->before( $checkAllButton );
		}*/

		return true;
	}

	private function error( ParserOutput $po, Document $dom, DOMElement $tableElement, string $msg ): bool {
		$errorElement = $dom->createElement( 'span' );
		$errorElement->setAttribute( 'class', 'error' );
		$errorElement->textContent = $this->msg( 'tcp-error-wrapper', $this->msg( $msg )->plain() )
			->plain();
		$tableElement->before( $errorElement );
		$this->trackingCategories->addTrackingCategory( $po, 'tcp-error-tracking-category',
			$this->page );
		return false;
	}
}
