/**
 * Table Checklist Project Draft
 * @author rail <rail@wiki.gg>
 * @author alex4401 <alex@wiki.gg>
 */

const WikiId = mw.config.get( 'wgWikiID' );


const tableChecklist = {
    setUiCheckboxState( targetTable, checkbox, value ) {
        const
            isSortable = targetTable.classList.contains( 'sortable' ),
            cellElement = checkbox.parentNode;
        checkbox.checked = value;
        if ( isSortable ) {
            $( cellElement ).data( 'sortValue', value ? '1' : '0' );
        }
    },

    
    /**
     * Triggered when the checkbox status is changed
     */
    check( checkBox, parentTable, targetRow ) {
        const
            tableId = parentTable.getAttribute( 'id' ),
            checkBoxState = checkBox.checked;

        const rowElement = checkBox.parentNode.parentNode;
        // Sanity check - this operation should be a no-op if the checkbox is not correctly placed in a table row
        if ( rowElement.tagName !== 'TR' ) {
            return;
        }

        const rowId = rowElement.getAttribute( 'data-row-key' );
        tableChecklist.addStorageEntry( tableId, rowId, checkBoxState );

        // Sync jquery.tablesorter sort keys if needed
        this.setUiCheckboxState( parentTable, checkBox, checkBoxState );
    },


    /**
     * Returns a storage key for a given table ID.
     */
    getStorageKey( tableId ) {
        return `tableChecklist:${WikiId}:${tableId}`;
    },


    /**
     * Get parsed JSON values from localStorage
     */
    getTableStorage( tableId ) {
        let storageKey = this.getStorageKey( tableId );
        let rawData = mw.storage.get( storageKey );

        // No data is saved in storage
        if ( rawData === null ) {
            return null;
        }

        let dataObject = JSON.parse( rawData );

        // On every data retrieval, save it again just to reset the expiry time
        tableChecklist.setTableStorage( tableId, dataObject );

        return dataObject;
    },


    /**
     * Add information about the current state of table row to data in localStorage
     */
    addStorageEntry( tableId, rowId, rowState ) {
        let storageData = tableChecklist.getTableStorage( tableId );

        if ( storageData === null ) {
            storageData = {};
        }

        // There is no need to store `false` as a value
        // Only save `true` to preserve localStorage space
        if ( storageData[ rowId ] && rowState === false ) {
            delete storageData[ rowId ];
        } else {
            storageData[ rowId ] = 1;
        }

        tableChecklist.setTableStorage( tableId, storageData );
    },


    /**
     * Set stringified JSON data to localStorage with a set expiry time
     */
    setTableStorage( tableId, data ) {
        let storageKey = this.getStorageKey( tableId );
        let stringifiedData = JSON.stringify( data );
        let storageTTL = 3600 * 24 * 30; // 1 month (in seconds)

        mw.storage.set( storageKey, stringifiedData, storageTTL );
    },


    /**
     * Mass selection and unselection of all tracking checkboxes in a table
     */
    massSelect( targetTable ) {
        let checkBoxes = Array.from( targetTable.querySelectorAll( 'td[ data-mw-tcp="item" ] > input' ) );

        let checkStatuses = checkBoxes.map( checkBox => checkBox.checked );
        // Minor optimisation to avoid scanning every single element - search for the first one that contradicts the
        // theory
        let areAllSelected = checkStatuses.find( checkedValue => checkedValue === false ) !== false;
        let areNoneSelected = !checkStatuses.find( checkedValue => checkedValue === true );

        let clickEvent = new MouseEvent( 'click', {
            view: window,
            bubbles: true,
            cancelable: false
        } );

        if ( areAllSelected || areNoneSelected ) {
            for ( const checkBox of checkBoxes ) {
                checkBox.dispatchEvent( clickEvent );
            }
        } else {
            // Select all unselected
            for ( const checkBox of checkBoxes ) {
                if ( !checkBox.checked ) {
                    checkBox.dispatchEvent( clickEvent );
                }
            }
        }
    },


    /**
     * Create necessary UI – add interactive checkboxes in each row
     */
    hydrateUI( targetTable ) {
        let tableBody = targetTable.querySelector( 'tbody' );
        let tableRows = tableBody.querySelectorAll( 'tr' );
        let isSortable = targetTable.classList.contains( 'sortable' );
        let tableId = targetTable.getAttribute( 'id' );
        let tableData = tableChecklist.getTableStorage( tableId );

        // Hydrate check-all button
        /*const massSelectButton = targetTable.previousElementSibling;
        if ( massSelectButton && massSelectButton.getAttribute( 'data-mw-tcp' ) === 'checkAll' ) {
            massSelectButton.addEventListener( 'click', () => {
                tableChecklist.massSelect( targetTable );
            } );
            massSelectButton.removeAttribute( 'disabled' );
        }*/

        // Hydrate table header

        // Hydrate checklist inputs
        tableRows.forEach( ( row, index ) => {
            // Check this row has an associated key
            const rowKey = row.getAttribute( 'data-row-key' );
            if ( rowKey === null ) {
                return;
            }

            const checklistColumn = row.firstElementChild;
            if ( !checklistColumn || checklistColumn.getAttribute( 'data-mw-tcp' ) !== 'item' ) {
                return;
            }

            const checklistBox = checklistColumn.firstElementChild;
            checklistBox.setAttribute( 'title', mw.msg( 'tcp-tickthisrow' ) );
            checklistBox.removeAttribute( 'disabled' );

            // TODO: optimise by reusing a callback
            checklistBox.addEventListener( 'change', () => {
                tableChecklist.check( checklistBox, targetTable, row );
            } );

            // Apply data saved in browser storage to tables found on page
            tableChecklist.setUiCheckboxState( targetTable, checklistBox, tableData !== null && tableData[ rowKey ] );
        } );
    },


    init( pageContent ) {
    	let foundTables = pageContent[ 0 ].querySelectorAll( '[ data-mw-tcp="root" ]' );

        if ( !foundTables ) {
            return;
        }

        for ( const tableElement of foundTables ) {
            let tableId = tableElement.getAttribute( 'id' );

            // Table has to have a unique identifier
            // This does not detect two tables with the same ID on one page
            if ( !tableId || tableId === '' ) {
                return console.error( 'Table Checklist: Found a table without unique identifier. Skipping…' );
            }

            tableChecklist.hydrateUI( tableElement );
        }
    },
};


mw.hook( 'wikipage.content' ).add( $content => {
 	tableChecklist.init( $content );
} );
