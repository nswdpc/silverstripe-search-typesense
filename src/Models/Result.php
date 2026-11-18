<?php

namespace NSWDPC\Search\Typesense\Models;

use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Model\ModelData;

/**
 * Represents a single result.
 * This class can be overridden in your project to provide custom result handling (e.g get values based on property requested)
 * You can specify a template to render the result, or by default it will render into this class' path
 */
class Result extends ModelData
{
    use Configurable;

    use Injectable;

    private static string $template = "";

    /**
     * Create a result using a hit from the search results returned from Typesense
     */
    public function __construct(protected array $result, protected array $highlight, protected array $highlights, protected int $text_match, protected array $text_match_info)
    {
    }

    #[\Override]
    public function __set(string $property, mixed $value): void
    {
        $this->result[$property] = $value;
    }

    #[\Override]
    public function __get(string $property): mixed
    {
        return $this->result[$property] ?? null;
    }

    #[\Override]
    public function __isset(string $property): bool
    {
        return array_key_exists($property, $this->result);
    }

    /**
     * Public method to get the search result item from this result
     * This is used in loops within a template to allow a result the flexibility render itself
     * rather than have a predetermined rendering
     * e.g. <% if $SearchResultItem %>{$Me}<% else %> ... <% end_if %>
     */
    public function SearchResultItem(): ?TypesenseSearchResult
    {
        return $this->getTypesenseSearchResult();
    }

    /**
     * Return a TypesenseSearchResult instance containing the search result data
     */
    protected function getTypesenseSearchResult(): ?TypesenseSearchResult
    {
        if (isset($this->result['TypesenseSearchResultData'])) {
            return TypesenseSearchResult::create($this->result['TypesenseSearchResultData']);
        }

        return null;
    }

    /**
     * Return a template name based on the ClassName field provided in the
     * array returned from the indexed object's getTypesenseSearchResult() value
     * ClassName is one of the 'default_collection_fields'
     * If your class is \My\App\Record the template should be located in a theme or project
     * at /templates/My/App/Record_TypesenseSearchResult.ss
     */
    public function getTemplateName(): ?string
    {
        $template = $this->ClassName;
        if (!$template) {
            return null;
        }

        return $template . "_TypesenseSearchResult";
    }

    /**
     * Render a result using one of the custom templates
     * This allows customisation of the result on a per-template basis
     * The template ordering is:
     *  1. Class based template returned from getTemplateName()
     *  2. Configured template, if set
     *  3. Template based on this class name
     */
    #[\Override]
    public function forTemplate(): string
    {
        $templates = [];
        if (($classBasedTemplate = $this->getTemplateName()) !== null && ($classBasedTemplate = $this->getTemplateName()) !== '') {
            $templates[] = $classBasedTemplate;
        }

        $template = self::config()->get('template');
        if ($template !== "") {
            $templates[] = $template;
        }

        $templates[] = self::class;
        return $this->renderWith(array_filter($templates));
    }
}
