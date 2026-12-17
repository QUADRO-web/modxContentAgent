# ContentAgent

Lets Claude and other AI agents edit MODX 3 pages with ContentBlocks: read, create, edit and publish pages, and upload images. Each editor connects with their own MODX user, and an agent can never do more than that user can in the manager. Nothing can be deleted.

Requires MODX 3, PHP 8.1 and HTTPS.

1. Install the package. The user group "Administrator" gets access automatically.
2. For other groups, add the policy "ContentAgent" in the context "mgr" (Access Control Lists).
3. As an administrator, open Extras → ContentAgent and run "Check connection".
4. Add the address shown there as a custom connector in Claude, sign in with your MODX user and allow access.

Editors find the address and their own connections in the user menu under "AI agents".

On nginx, add this rule, because the .htaccess is not used there:

    location ~ ^/assets/components/contentagent/oauth\.php/ {
        rewrite ^ /assets/components/contentagent/oauth.php last;
    }
