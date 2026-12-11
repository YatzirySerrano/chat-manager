import {
    Archive,
    BadgeCheck,
    Banknote,
    BellRing,
    Bot,
    Building2,
    ChartNoAxesCombined,
    ClipboardCheck,
    ContactRound,
    FileText,
    HardDriveDownload,
    History,
    KeyRound,
    LayoutGrid,
    MessageCircle,
    MessageSquareText,
    MessagesSquare,
    Palette,
    PlugZap,
    ScrollText,
    Send,
    ServerCog,
    FolderTree,
    ListChecks,
    Settings,
    ShieldCheck,
    Sparkles,
    Tags,
    UserCog,
    Users,
    MonitorSmartphone,
} from "@lucide/vue";
import { computed } from "vue";
import { useFeatures } from "@/composables/useFeatures";
import { usePermissions } from "@/composables/usePermissions";
import { useTeamChatUnread } from "@/composables/useTeamChatUnread";
import { dashboard } from "@/routes";
import { edit as appearanceEdit } from "@/routes/admin/appearance";
import { index as auditIndex } from "@/routes/admin/audit";
import { index as aiIndex } from "@/routes/admin/ai";
import { index as chatbotIndex } from "@/routes/admin/chatbot";
import { edit as missingInfoEdit } from "@/routes/admin/missing-info";
import { index as attentionIndex } from "@/routes/attention";
import { index as historyIndex } from "@/routes/admin/history";
import { index as historyImportIndex } from "@/routes/admin/history-import";
import { index as personalItemsIndex } from "@/routes/admin/personal-items";
import { edit as profileEdit } from "@/routes/profile";
import { index as rolesIndex } from "@/routes/admin/roles";
import { index as storageIndex } from "@/routes/admin/storage";
import { edit as platformSettings } from "@/routes/admin/settings";
import { index as systemIndex } from "@/routes/admin/system";
import { index as usersIndex } from "@/routes/admin/users";
import { index as connectionsIndex } from "@/routes/connections";
import { index as contactsIndex } from "@/routes/contacts";
import { index as conversationsIndex } from "@/routes/conversations";
import { index as internalChatIndex } from "@/routes/team-chat/internal";
import { index as webMessagesIndex } from "@/routes/web-messages";
import { index as departmentsIndex } from "@/routes/departments";
import { index as integrationTokensIndex } from "@/routes/integrations/tokens";
import { index as quickRepliesIndex } from "@/routes/quick-replies";
import { index as reportsIndex } from "@/routes/reports";
import { index as controlDeskIndex } from "@/routes/control-desk";
import { index as authorizedCreditsIndex } from "@/routes/authorized-credits";
import { index as volanteCreditsIndex } from "@/routes/volante-credits";
import { index as tagsIndex } from "@/routes/tags";
import { index as categoriesIndex } from "@/routes/categories";
import { index as teamChatIndex } from "@/routes/team-chat";
import { index as templatesIndex } from "@/routes/templates";
import type { NavItem } from "@/types";

export type NavSection = {
    label: string;
    items: (NavItem & { description: string })[];
};

/**
 * Navigation derived from the effective permissions of the current user, so
 * the sidebar never offers anything unauthorized (the backend still enforces
 * every access).
 */
export function useNavigation() {
    const { can, canAny } = usePermissions();
    const teamChatUnread = useTeamChatUnread();
    const { phaseTwo } = useFeatures();

    const sections = computed<NavSection[]>(() => {
        const result: NavSection[] = [];
        const general: NavSection["items"] = [];

        if (can("dashboard.view")) {
            general.push({
                title: "Panel principal",
                description: "Resumen de la operación",
                href: dashboard(),
                icon: LayoutGrid,
            });
        }

        if (can("reports.view")) {
            general.push({
                title: "Reportes",
                description: "Indicadores, tiempos y tendencias",
                href: reportsIndex(),
                icon: ChartNoAxesCombined,
            });
        }

        // «Mesa de control»: the management panel for supervisors, the own
        // board for analysts (the index route picks which one).
        if (canAny("control-desk.view-team", "control-desk.view-own")) {
            general.push({
                title: "Mesa de control",
                description: can("control-desk.view-team")
                    ? "Metas, tiempos y calidad del equipo"
                    : "Tu producción, metas y tiempos",
                href: controlDeskIndex(),
                icon: ClipboardCheck,
            });
        }

        // «Créditos de volantes»: the weekly credit report for management
        // (the same reach as the Gerencia panel).
        if (can("control-desk.view-team")) {
            general.push({
                title: "Créditos de volantes",
                description: "Créditos autorizados por semana",
                href: volanteCreditsIndex(),
                icon: Banknote,
            });
            general.push({
                title: "Créditos autorizados",
                description: "Gestores, gerentes y subgerentes por semana",
                href: authorizedCreditsIndex(),
                icon: BadgeCheck,
            });
        }

        if (general.length > 0) {
            result.push({ label: "General", items: general });
        }

        // Exported files are not a module of their own: small ones download
        // from the module, large ones from their notification or from the
        // recent files of the module's «Exportar» menu.

        const attention: NavSection["items"] = [];

        if (can("conversations.view")) {
            attention.push({
                title: "Conversaciones",
                description: "WhatsApp, Messenger e Instagram",
                href: conversationsIndex(),
                icon: MessagesSquare,
            });

            // The web chat has its own inbox, apart from WhatsApp and Meta.
            attention.push({
                title: "Mensajes web",
                description: "Chat de tu página web",
                href: webMessagesIndex(),
                icon: MonitorSmartphone,
            });
        }

        if (can("attention.view")) {
            attention.push({
                title: "Seguimiento de atención",
                description: "Agentes, clientes esperando y alertas",
                href: attentionIndex(),
                icon: BellRing,
            });
        }

        if (can("contacts.view")) {
            attention.push({
                title: "Contactos",
                description: "Personas, procedencia e historial",
                href: contactsIndex(),
                icon: ContactRound,
            });
        }

        if (canAny("tags.view", "tags.manage")) {
            attention.push({
                title: "Etiquetas",
                description: "Clasifica contactos y conversaciones",
                href: tagsIndex(),
                icon: Tags,
            });
        }

        if (
            canAny(
                "quick-replies.use",
                "quick-replies.manage",
                "quick-replies.personal",
                "supervision.view-personal",
            )
        ) {
            attention.push({
                title: "Respuestas rápidas",
                description: "Textos para insertar con «/»",
                href: quickRepliesIndex(),
                icon: MessageSquareText,
            });
        }

        if (attention.length > 0) {
            result.push({ label: "Atención", items: attention });
        }

        const team: NavSection["items"] = [];

        if (can("team-chat.use")) {
            team.push({
                title: "Chat interno",
                description: "Mensajes privados y grupos del equipo",
                href: teamChatIndex(),
                icon: MessageCircle,
                badge: teamChatUnread.value,
            });
        }

        // Field staff writing to the analysts (Chat interno channel).
        if (can("team-chat.internal-channel.write")) {
            team.push({
                title: "Escribir a analistas",
                description: "Envía tus solicitudes sin WhatsApp",
                href: internalChatIndex(),
                icon: Send,
            });
        }

        if (can("departments.view")) {
            team.push({
                title: "Departamentos",
                description: "Equipos y sus miembros",
                href: departmentsIndex(),
                icon: Building2,
            });
        }

        if (can("users.view")) {
            team.push({
                title: "Usuarios",
                description: "Cuentas, roles y estado",
                href: usersIndex(),
                icon: Users,
            });
        }

        if (team.length > 0) {
            result.push({ label: "Equipo", items: team });
        }

        const admin: NavSection["items"] = [];

        if (canAny("connections.view", "connections.manage")) {
            admin.push({
                title: "Conexiones",
                description: "Canales de atención y su estado",
                href: connectionsIndex(),
                icon: PlugZap,
            });
        }

        if (can("connections.chatbot")) {
            admin.push({
                title: "Chatbot",
                description: "Menú de bienvenida y palabras clave",
                href: chatbotIndex(),
                icon: Bot,
            });
        }

        if (can("connections.ai")) {
            admin.push({
                title: "Inteligencia artificial",
                description: "Claude o ChatGPT contesta por ti",
                href: aiIndex(),
                icon: Sparkles,
            });
        }

        if (canAny("templates.view", "templates.manage")) {
            admin.push({
                title: "Plantillas de WhatsApp",
                description: "Plantillas aprobadas por Meta",
                href: templatesIndex(),
                icon: FileText,
            });
        }

        if (canAny("integrations.view", "integrations.manage")) {
            admin.push({
                title: "Integraciones",
                description: "Claves de acceso para otros sistemas",
                href: integrationTokensIndex(),
                icon: KeyRound,
            });
        }

        if (can("roles.view")) {
            admin.push({
                title: "Roles y permisos",
                description: "Qué puede hacer y ver cada persona",
                href: rolesIndex(),
                icon: ShieldCheck,
            });
        }

        if (can("audit.view")) {
            admin.push({
                title: "Auditoría",
                description: "Historial de operaciones",
                href: auditIndex(),
                icon: ScrollText,
            });
        }

        if (can("history-import.view")) {
            admin.push({
                title: "Importar de Whaticket",
                description: "Traer conversaciones anteriores de Whaticket",
                href: historyImportIndex(),
                icon: History,
            });
        }

        if (can("history-import.archive-view")) {
            admin.push({
                title: "Historial importado",
                description: "Consultar conversaciones importadas",
                href: historyIndex(),
                icon: Archive,
            });
        }

        if (can("supervision.view-personal")) {
            admin.push({
                title: "Elementos personales",
                description:
                    "Alias, colores y respuestas personales del equipo",
                href: personalItemsIndex(),
                icon: UserCog,
            });
        }

        if (can("system.view")) {
            admin.push({
                title: "Sistema",
                description: "Estado técnico y tareas con error",
                href: systemIndex(),
                icon: ServerCog,
            });
            admin.push({
                title: "Almacenamiento",
                description: "Conexión con el NAS y archivos guardados",
                href: storageIndex(),
                icon: HardDriveDownload,
            });
        }

        if (can("categories.manage")) {
            admin.push({
                title: "Categorías de solicitud",
                description: "Tipos de solicitud y sus reglas de servicio",
                href: categoriesIndex(),
                icon: FolderTree,
            });
        }

        if (can("settings.view") && phaseTwo.value) {
            admin.push({
                title: "Información faltante",
                description: "Lo que se le pide al cliente cuando falta algo",
                href: missingInfoEdit(),
                icon: ListChecks,
            });
        }

        if (can("settings.view")) {
            admin.push({
                title: "Configuración",
                description: "Horarios y parámetros",
                href: platformSettings(),
                icon: Settings,
            });
        }

        if (can("appearance.view")) {
            admin.push({
                title: "Personalización",
                description: "Color de la plataforma",
                href: appearanceEdit(),
                icon: Palette,
            });
        }

        if (admin.length > 0) {
            result.push({ label: "Administración", items: admin });
        }

        return result;
    });

    /**
     * Where the logo leads, with the same order as the server's LandingPage
     * («/» and after signing in): the main panel when allowed, otherwise the
     * conversations, the internal chat or, as a last resort, the profile.
     */
    const home = computed(() => {
        if (can("dashboard.view")) {
            return dashboard();
        }

        if (can("conversations.view")) {
            return conversationsIndex();
        }

        return can("team-chat.use") ? teamChatIndex() : profileEdit();
    });

    return { sections, home };
}
