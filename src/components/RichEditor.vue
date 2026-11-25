<!--
  The message editor (Tiptap): bold, italic, lists, quote and links. Emits
  HTML for the rich part and plain text for the alternative part.
-->
<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { EditorContent, useEditor } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import { Bold, Italic, Link, List, ListOrdered, TextQuote } from '@lucide/vue'

const props = defineProps<{ initial: string }>()
const emit = defineEmits<{ change: [{ html: string, text: string }] }>()

const editor = useEditor({
	content: props.initial,
	extensions: [StarterKit.configure({
		heading: false,
		codeBlock: false,
		link: { openOnClick: false, autolink: true, defaultProtocol: 'https' },
	})],
	editorProps: { attributes: { class: 'tg-editor__prose', 'aria-label': 'Message' } },
	onUpdate: ({ editor: e }) => emit('change', { html: e.getHTML(), text: e.getText({ blockSeparator: '\n\n' }) }),
	onCreate: ({ editor: e }) => {
		emit('change', { html: e.getHTML(), text: e.getText({ blockSeparator: '\n\n' }) })
		// Replies start with the cursor above the quote.
		e.commands.focus('start')
	},
})
onBeforeUnmount(() => editor.value?.destroy())

const linkOpen = ref(false)
const linkUrl = ref('')
function openLink() {
	linkUrl.value = editor.value?.getAttributes('link').href ?? ''
	linkOpen.value = true
}
function applyLink() {
	const url = linkUrl.value.trim()
	const chain = editor.value?.chain().focus().extendMarkRange('link')
	if (!chain) return
	if (url) chain.setLink({ href: /^[a-z]+:/i.test(url) ? url : `https://${url}` }).run()
	else chain.unsetLink().run()
	linkOpen.value = false
}

defineExpose({ insertHtml: (html: string) => editor.value?.chain().focus('end').insertContent(html).run() })
</script>

<template>
	<div class="tg-editor">
		<div class="tg-editor__bar" role="toolbar" aria-label="Formatting">
			<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('bold') }" aria-label="Bold" @click="editor?.chain().focus().toggleBold().run()"><Bold :size="16" /></button>
			<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('italic') }" aria-label="Italic" @click="editor?.chain().focus().toggleItalic().run()"><Italic :size="16" /></button>
			<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('bulletList') }" aria-label="Bulleted list" @click="editor?.chain().focus().toggleBulletList().run()"><List :size="16" /></button>
			<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('orderedList') }" aria-label="Numbered list" @click="editor?.chain().focus().toggleOrderedList().run()"><ListOrdered :size="16" /></button>
			<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('blockquote') }" aria-label="Quote" @click="editor?.chain().focus().toggleBlockquote().run()"><TextQuote :size="16" /></button>
			<span class="tg-editor__linkwrap">
				<button type="button" class="tg-icon-btn" :class="{ 'tg-icon-btn--active': editor?.isActive('link') }" aria-label="Link" @click="openLink"><Link :size="16" /></button>
				<form v-if="linkOpen" class="tg-editor__link" @submit.prevent="applyLink">
					<input v-model="linkUrl" type="url" placeholder="https://" aria-label="Link address" autofocus @keydown.esc="linkOpen = false">
					<button type="submit" class="tg-btn tg-btn--primary">OK</button>
				</form>
			</span>
		</div>
		<EditorContent :editor="editor" class="tg-editor__content" />
	</div>
</template>

<style scoped>
.tg-editor { display: flex; flex-direction: column; min-height: 0; flex: 1; }
.tg-editor__bar { display: flex; align-items: center; gap: 1px; padding: 4px 0; border-bottom: 1px solid var(--tg-hairline); }
.tg-root .tg-editor__bar .tg-icon-btn { width: 30px; height: 30px; border-radius: 6px; }
.tg-editor__linkwrap { position: relative; }
.tg-editor__link { position: absolute; left: 0; top: 36px; z-index: 30; display: flex; gap: 6px; padding: 6px; border-radius: var(--tg-radius-lg); background: var(--tg-bg); border: 1px solid var(--tg-border); box-shadow: var(--tg-shadow-lg); }
.tg-editor__link input { width: 240px; height: 34px; min-height: 0; margin: 0; }
.tg-editor__link .tg-btn { height: 34px; }
.tg-editor__content { flex: 1; overflow-y: auto; padding: 12px 0; cursor: text; }
</style>

<style>
.tg-editor__prose { min-height: 180px; outline: none; font: 14.5px/1.6 var(--tg-font); color: var(--tg-text); }
/* Nextcloud styles every contenteditable div as a small text box
   (130px wide, 36px high, bordered); undo that for the editor. */
.tg-root div.tg-editor__prose[contenteditable] {
	width: 100%; height: auto; min-height: 180px; margin: 0; padding: 0;
	border: 0; border-radius: 0; background: transparent; box-shadow: none;
}
.tg-editor__prose p { margin: 0 0 .6em; }
.tg-editor__prose ul, .tg-editor__prose ol { padding-left: 1.4em; margin: 0 0 .6em; }
.tg-editor__prose ul { list-style: disc; }
.tg-editor__prose ol { list-style: decimal; }
.tg-editor__prose blockquote { margin: .4em 0; padding-left: 12px; border-left: 3px solid var(--tg-border-strong); color: var(--tg-muted); }
.tg-editor__prose a { color: var(--tg-primary); text-decoration: underline; }
</style>
