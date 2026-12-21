<script setup>
defineProps({
    sizeClass: {
        type: String,
        default: 'h-5 w-5',
    },
});
</script>

<template>
    <svg
        :class="sizeClass"
        viewBox="0 0 24 24"
        fill="currentColor"
        aria-hidden="true"
    >
        <path
            d="M12 8.1L12.8 8.0L13.4 5.4L14.1 8.6C15.2 9.2 16.4 8.2 17.4 7.2C19.4 7.0 21.3 7.2 23.0 8.8Q20.2 10.8 19.0 14.5Q17.0 12.7 15.1 15.8Q13.5 14.9 12.0 18.6Q10.5 14.9 8.9 15.8Q7.0 12.7 5.0 14.5Q3.8 10.8 1.0 8.8C2.7 7.2 4.6 7.0 6.6 7.2C7.6 8.2 8.8 9.2 9.9 8.6L10.6 5.4L11.2 8.0Z"
        />
    </svg>
</template>
