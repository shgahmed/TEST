<?php

namespace EstateOS\IAM\Contracts;

/** Host modules record their own audited events through this contract. */
interface AuditWriter
{
    /**
     * @param  array{module:string,page?:?string,action:string,event?:string,subject_type?:?string,subject_id?:?int,subject_label?:?string,outcome?:string,reason?:?string,before?:?array,after?:?array,organization_id?:?int}  $entry
     */
    public function record(array $entry): void;
}
