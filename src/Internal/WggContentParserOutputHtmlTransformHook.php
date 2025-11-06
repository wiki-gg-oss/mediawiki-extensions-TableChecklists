<?php

namespace MediaWiki\Extension\TableChecklists\Internal;

use MediaWiki\Content\Content;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;

interface WggContentParserOutputHtmlTransformHook {
    public function onWggContentParserOutputHtmlTransform(
        Content $content,
        Title $title,
        ParserOutput $parserOutput,
        array &$otStages
    ): void;
}
