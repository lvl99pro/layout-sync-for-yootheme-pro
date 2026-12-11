<?php

declare(strict_types=1);

namespace LayoutSync;

/** What a history item is. Stored as the string value. */
enum Kind: string
{
    /** A top-level key of the theme config, e.g. `header`. */
    case ConfigGroup = 'config-group';
    /** One entry of the storage record's `templates`. */
    case Template = 'template';
    /** One entry of the storage record's `library`. */
    case Library = 'library';
    /** A whole storage map (`templates` or `library`), recorded only when a save wipes it. */
    case Storage = 'storage';
    /** The builder layout of one page/post (WordPress) or article (Joomla); item = its id. */
    case Page = 'page';
}
