<?php

namespace Laragento\GraphQl;

/** The page of a list that a question asks for, checked as Magento checks it */
final class Page
{
    private function __construct(public readonly int $number, public readonly int $size) {}

    /**
     * @param  array{currentPage: int, pageSize: int}  $args  of the field
     * @param  int|null  $most  how many a page may have
     */
    public static function of(array $args, ?int $most = null): self
    {
        foreach (['currentPage', 'pageSize'] as $name) {
            if ($args[$name] < 1) {
                throw new GraphQlException("{$name} value must be greater than 0.");
            }
        }
        if ($most !== null && $args['pageSize'] > $most) {
            throw new GraphQlException("Maximum pageSize is {$most}");
        }

        return new self($args['currentPage'], $args['pageSize']);
    }

    public function pages(int $total): int
    {
        return (int) ceil($total / $this->size);
    }

    /** The part of a whole list that is on this page */
    public function slice(array $all): array
    {
        return array_slice($all, ($this->number - 1) * $this->size, $this->size);
    }

    /** @return array{current_page: int, page_size: int, total_pages: int} the "page_info" of Magento */
    public function info(int $pages): array
    {
        return ['current_page' => $this->number, 'page_size' => $this->size, 'total_pages' => $pages];
    }

    /** The mistake of a page that is not there */
    public function tooFar(int $pages): GraphQlException
    {
        return new GraphQlException("currentPage value {$this->number} specified is greater than the {$pages} page(s) available.");
    }
}
