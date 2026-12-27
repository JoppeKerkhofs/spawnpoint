<script setup lang="ts">
import { computed } from 'vue';
import PublicDocument from '@/components/PublicDocument.vue';
import type { DocumentSection } from '@/components/PublicDocument.vue';
import { t } from '@/lib/i18n';

// The policy of the iPhone and iPad app, which the App Store links to. The panel's own is Privacy.vue.
const maker = 'Jules Torfs';
const email = 'jules@amps.be';

const sections = computed((): DocumentSection[] => [
    {
        title: t('Who is responsible'),
        intro: t(
            'The app is made by :maker, who you can reach at :email. Whoever runs your panel is responsible for the data on it.',
            { maker, email },
        ),
        points: [
            t(
                'On the panel are your account, the activity log, and the servers with their files, logs and backups. Ask whoever runs it about that data, or read the privacy policy of the panel itself.',
            ),
            t(
                'The maker of the app cannot see what is on a panel that someone else runs.',
            ),
        ],
    },
    {
        title: t('What the app keeps on your device'),
        points: [
            t(
                'Your access token, in the iOS Keychain. It is what signs you in to the panel.',
            ),
            t(
                "Your panel's address and your choices in the app, such as which alerts you want.",
            ),
            t(
                'The last server list, with server names, addresses, state and the names of players who were online. The widgets show it, and the app compares it with the next list to notice a crash or a player joining.',
            ),
            t(
                'Files you download, in temporary storage, so you can save or share them.',
            ),
            t(
                'If you back up your device, the backup can contain the address, your choices and the last server list.',
            ),
        ],
    },
    {
        title: t('What the app sends to your panel'),
        points: [
            t('Your token, with every request, so the panel knows it is you.'),
            t(
                'What you do: starting or stopping a server, console commands, files you edit or upload, a picture you choose for a server, and the forms you fill in.',
            ),
            t(
                'When you pair with a code: the kind of device, such as "Spawnpoint on iPhone".',
            ),
            t(
                'Like any server, the panel also sees your IP address. File transfers and the live console go through the panel to the computer that runs the server.',
            ),
            t(
                'The app and its widgets also contact the panel in the background, to refresh the widgets and check for alerts.',
            ),
        ],
    },
    {
        title: t('Other services that see a request'),
        points: [
            t(
                "Modrinth, CurseForge and Feed The Beast: pictures of mods and modpacks load directly from them. That service sees your IP address and which picture was asked for, never your token or your panel's address.",
            ),
            t(
                'The link to the Minecraft EULA opens minecraft.net, which has its own privacy policy.',
            ),
        ],
    },
    {
        title: t('What the maker of the app receives'),
        intro: t('Your data is not sold or shared.'),
        points: [
            t(
                'From the app itself: nothing. It does not contact a server of the maker, unless the maker also runs the panel you use. The privacy policy of that panel then applies.',
            ),
            t(
                'From Apple: download numbers and, only if you chose to share analytics with app developers in the iOS settings, crash reports and usage figures. They do not tell who you are.',
            ),
            t(
                'From you: your email address and what you write, if you ask for help. It is used only to help you, kept no longer than needed for that, and deleted when you ask.',
            ),
        ],
    },
    {
        title: t('Permissions the app asks for'),
        points: [
            t(
                'Camera: only to scan a sign-in QR code. No picture is saved or sent.',
            ),
            t(
                'Face ID: to confirm actions such as stopping a server. iOS only tells the app whether it worked.',
            ),
            t(
                'Notifications: made on your device by the app. They do not pass through a server of the maker.',
            ),
            t(
                'For a server picture or an upload, the app gets only the photo or file you pick. It reads the clipboard only when you tap Paste.',
            ),
        ],
    },
    {
        title: t('How to delete your data'),
        points: [
            t(
                "Sign out in the app's Settings. This removes the token and the last server list from your device.",
            ),
            t(
                'Then delete the app, which removes the rest. Sign out first, because iOS can keep a Keychain item after an app is deleted.',
            ),
            t(
                'Remove the token on the panel, under Settings, API tokens, so it can no longer be used.',
            ),
            t(
                'To delete your account or anything else on the panel, ask whoever runs it.',
            ),
        ],
    },
    {
        title: t('Your rights'),
        points: [
            t(
                'You can ask the maker of the app what they hold about you, and have it corrected or deleted. That will be at most your emails.',
            ),
            t(
                'If the European data protection rules apply to you, you can also complain to the data protection authority of your country.',
            ),
        ],
    },
    {
        title: t('Changes'),
        points: [
            t(
                'If the app starts handling data differently, this page and its date are updated.',
            ),
        ],
    },
]);
</script>

<template>
    <PublicDocument
        :title="t('Privacy policy of the iPhone and iPad app')"
        :description="
            t(
                'The Spawnpoint app connects your iPhone or iPad to a panel that you or someone you know runs. What you do in the app goes to that panel, not to the maker of the app. The app has no ads, no analytics and no tracking.',
            )
        "
        :sections="sections"
    >
        <template #footer>
            {{ t('In effect from 27 December 2026.') }}
            {{
                t(
                    'Not an official Minecraft product. Not approved by or associated with Mojang or Microsoft.',
                )
            }}
        </template>
    </PublicDocument>
</template>
