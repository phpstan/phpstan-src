<?php

namespace Reindent;

function (): void {
    if (unwrap()) {
        foo(
            1,
            /**
             * doc
             */
            2,
        );
    }

    wrap(
        1,

        // comment
        2,
    );
};
