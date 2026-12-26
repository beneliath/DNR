// Public archive and subscription controls do not need the signed-in workspace.
import {wireAudiencePagination} from './audience-pagination.mjs';
import {wireSelectMenus} from './message-monkey/select-menu.mjs';

wireAudiencePagination();
wireSelectMenus();
