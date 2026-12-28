<?php

declare(strict_types=1);

return [
    'discarded' => 'The workspace “:workspace” these pages were in was discarded, so they are not on the site.',
    'list_waiting' => 'New pages that are not in this list yet: :pages. They wait in the workspace “:workspace” until somebody publishes it.',
    'open_workspace' => 'Open workspace',
    'person_needed' => 'Imported pages wait in a workspace on this site, so nothing was imported: name the person the import runs for, somebody who may create workspaces.',
    'person_refused' => 'Imported pages wait in a workspace on this site and :person may not create one, so nothing was imported: name somebody who may, or give :person that right.',
    'published' => 'The workspace “:workspace” has been published, so its pages went to Pages.',
    'retry_closed' => 'The workspace “:workspace” has already been approved, and nothing may be added to it after that. Its status: :status. Nothing more was imported. Import the same file again: pages that are here already are left out, and the others go into a new workspace with its own approval.',
    'retry_discarded' => 'The workspace “:workspace” this import went into was discarded. Nothing more was imported. Import the same file again: its pages go into a new workspace.',
    'retry_in_review' => 'The workspace “:workspace” waits for approval, and nothing may be added to it until that is done. Nothing more was imported. Open the workspace, choose “:request”, then retry the import.',
    'under_way' => 'The imported pages are in the workspace “:workspace”, so visitors do not see them yet: :pages. Status of the workspace: :status. Open it for the next step.',
    'waiting' => 'The imported pages wait in the workspace “:workspace”, so visitors do not see them yet: :pages. Open the workspace and check the pages, submit it for approval, then publish it. Approvals needed, each from a different person: :approvals. To change that number, choose Edit and open Approval workflow.',
];
